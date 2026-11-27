<?php
/**
 * Audit logger facade (CORE-FR-002).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Log;

use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;
use Rotosix\CatalogRelay\Vendor\Core\Loader\Schema;

/**
 * Static facade bound to the product that owns this library copy.
 */
final class Logger {

	const DEBUG   = 10;
	const INFO    = 20;
	const WARNING = 30;
	const ERROR   = 40;

	/**
	 * Bound product.
	 *
	 * @var ProductDescriptor|null
	 */
	private static $descriptor = null;

	/**
	 * Whether the product's tables are ready.
	 *
	 * @var bool
	 */
	private static $ready = false;

	/**
	 * Build a log policy: pure value, never touches the database.
	 *
	 * Keys: table, retention_days, max_rows (int|callable), ring, ring_sample, columns, dedup, csv_escape, privacy.
	 *
	 * @param array $cfg Configuration.
	 * @return LogPolicy
	 */
	public static function configure( array $cfg ): LogPolicy {
		return new LogPolicy( $cfg );
	}

	/**
	 * Bind the logger to a product (done by the Container).
	 *
	 * @param ProductDescriptor $d     Product.
	 * @param bool              $ready Whether its tables are ready.
	 * @return void
	 */
	public static function bind( ProductDescriptor $d, bool $ready = true ): void {
		self::$descriptor = $d;
		self::$ready      = $ready;
	}

	/**
	 * Currently bound product.
	 *
	 * @return ProductDescriptor|null
	 */
	public static function descriptor(): ?ProductDescriptor {
		return self::$descriptor;
	}

	/**
	 * Write an event. Never throws (AC-002-8).
	 *
	 * $fields: object_type, object_id, job_id, actor_type, actor_id, email (masked + hashed), context (array),
	 * columns (values for appended columns), dedup_key.
	 *
	 * @param int    $level  One of the level constants.
	 * @param string $action Event name.
	 * @param array  $fields Optional fields.
	 * @return void
	 */
	public static function log( int $level, string $action, array $fields = array() ): void {
		$d = self::$descriptor;
		if ( null === $d || ! self::$ready || ! $d->hasModule( 'log' ) ) {
			return;
		}
		try {
			self::write( $d, $level, $action, $fields );
		} catch ( \Throwable $e ) {
			LogHealth::writeFailed( $d, $e->getMessage() );
		}
	}

	/**
	 * Perform the insert.
	 *
	 * @param ProductDescriptor $d      Product.
	 * @param int               $level  Level.
	 * @param string            $action Action.
	 * @param array             $fields Fields.
	 * @return void
	 * @throws \RuntimeException When the database write fails.
	 */
	private static function write( ProductDescriptor $d, int $level, string $action, array $fields ): void {
		global $wpdb;
		$policy  = $d->logPolicy();
		$table   = Schema::table( $d, $policy->table );
		$context = isset( $fields['context'] ) && is_array( $fields['context'] ) ? $fields['context'] : array();
		$subject = null;
		if ( ! empty( $fields['email'] ) && is_string( $fields['email'] ) ) {
			$context['email'] = Redactor::maskEmail( $fields['email'] );
			$subject          = Redactor::subjectHash( $fields['email'] );
		}
		$context = apply_filters( $d->prefix . 'core_log_context', $context, $action, $fields );
		$context = is_array( $context ) ? $context : array();

		list( $actor_type, $actor_id ) = self::actor( $fields );
		$row                           = array(
			'ts_utc'       => gmdate( 'Y-m-d H:i:s' ),
			'level'        => $level,
			'actor_type'   => $actor_type,
			'actor_id'     => $actor_id,
			'object_type'  => mb_substr( (string) ( $fields['object_type'] ?? '' ), 0, 40, 'UTF-8' ), // Characters: wpdb refuses a split one.
			'object_id'    => mb_substr( (string) ( $fields['object_id'] ?? '' ), 0, 64, 'UTF-8' ),
			'action'       => mb_substr( $action, 0, 64, 'UTF-8' ),
			'job_id'       => isset( $fields['job_id'] ) ? (int) $fields['job_id'] : null,
			'subject_hash' => $subject,
			'context'      => $context ? wp_json_encode( $context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : null,
		);
		$formats                       = array(
			'ts_utc'       => '%s',
			'level'        => '%d',
			'actor_type'   => '%s',
			'actor_id'     => '%d',
			'object_type'  => '%s',
			'object_id'    => '%s',
			'action'       => '%s',
			'job_id'       => '%d',
			'subject_hash' => '%s',
			'context'      => '%s',
		);
		foreach ( $policy->columns as $name => $ddl ) {
			if ( isset( $fields['columns'][ $name ] ) ) {
				$row[ $name ]     = $fields['columns'][ $name ];
				$formats[ $name ] = '%s';
			}
		}
		$dedup_key = ( $policy->dedup && ! empty( $fields['dedup_key'] ) ) ? md5( (string) $fields['dedup_key'] ) : '';
		if ( '' !== $dedup_key ) {
			$row['dedup_key']     = $dedup_key;
			$formats['dedup_key'] = '%s';
		}
		$row = array_filter(
			$row,
			static function ( $v ) {
				return null !== $v;
			}
		);

		$suppress = $wpdb->suppress_errors( true );
		try {
			if ( '' !== $dedup_key ) {
				$affected = self::insertOrMerge( $table, $row, $formats, isset( $policy->columns['hits'] ) );
			} else {
				$cols     = array_keys( $row );
				$ok       = $wpdb->insert(
					$table,
					$row,
					array_map(
						static function ( $c ) use ( $formats ) {
							return $formats[ $c ];
						},
						$cols
					)
				);
				$affected = $ok ? 1 : false;
			}
			$error = $wpdb->last_error;
		} finally {
			$wpdb->suppress_errors( $suppress );
		}
		if ( false === $affected ) {
			throw new \RuntimeException( '' !== $error ? $error : 'log insert failed' );
		}
		LogHealth::writeRecovered( $d );
		if ( 1 === $affected ) {
			LogMaintenance::maybeEnforceCap( $d );
		}
	}

	/**
	 * INSERT ... ON DUPLICATE KEY UPDATE for deduplicated events.
	 *
	 * @param string $table   Table.
	 * @param array  $row     Column => value.
	 * @param array  $formats Column => placeholder.
	 * @param bool   $hits    Whether the table has the integer "hits" column.
	 * @return int|false Rows affected: 1 inserted, 2 merged, 0 unchanged; false on error.
	 */
	private static function insertOrMerge( string $table, array $row, array $formats, bool $hits ) {
		global $wpdb;
		$cols = array_keys( $row );
		// Column names come from the validated policy and a fixed whitelist; values go through prepare().
		$sql  = 'INSERT INTO %i (' . implode( ', ', array_fill( 0, count( $cols ), '%i' ) ) . ') VALUES (';
		$sql .= implode(
			', ',
			array_map(
				static function ( $c ) use ( $formats ) {
					return $formats[ $c ];
				},
				$cols
			)
		) . ') ON DUPLICATE KEY UPDATE ' . ( $hits ? 'hits = hits + 1' : 'id = id' );
		$args = array_merge( array( $table ), $cols, array_values( $row ) );
		return $wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- dynamic but whitelisted identifiers.
	}

	/**
	 * Resolve actor type and id.
	 *
	 * @param array $fields Fields.
	 * @return array {string, int}
	 */
	private static function actor( array $fields ): array {
		if ( isset( $fields['actor_type'] ) ) {
			return array( mb_substr( (string) $fields['actor_type'], 0, 8, 'UTF-8' ), (int) ( $fields['actor_id'] ?? 0 ) );
		}
		$uid = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0;
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return array( 'cli', (int) $uid );
		}
		return $uid > 0 ? array( 'user', $uid ) : array( 'system', 0 );
	}

	/**
	 * Forget the binding (tests).
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$descriptor = null;
		self::$ready      = false;
	}
}
