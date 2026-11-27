<?php
/**
 * Log health state (Site Health "log not writable" and friends).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Log;

use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;

/**
 * Stored in the non-autoloaded option {prefix}log_health. Written only on state changes so a failing log
 * never causes a write storm.
 */
final class LogHealth {

	/**
	 * How long the "row limit reached" hint stays after the last trim (seconds).
	 */
	const CAPPED_HINT_S = 604800;

	/**
	 * Stored write state per product (true: ok, false: failing), read once per request: a failing log writes the option
	 * once, not once per request, and a later successful write clears a failure stored by an earlier request.
	 *
	 * @var array<string,bool>
	 */
	private static $ok = array();

	/**
	 * Current state.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return array {ok, error, at, capped_at, migration_error, migration_target, migration_failed_at, migration_failures}
	 */
	public static function get( ProductDescriptor $d ): array {
		$v = get_option( $d->prefix . 'log_health' );
		return array_merge(
			array(
				'ok'                  => true,
				'error'               => '',
				'at'                  => 0,
				'capped_at'           => 0,
				'migration_error'     => '',
				'migration_target'    => '',
				'migration_failed_at' => 0,
				'migration_failures'  => 0,
			),
			is_array( $v ) ? $v : array()
		);
	}

	/**
	 * Record a failed log write (first failure only).
	 *
	 * @param ProductDescriptor $d     Product.
	 * @param string            $error Short error text.
	 * @return void
	 */
	public static function writeFailed( ProductDescriptor $d, string $error ): void {
		if ( ! self::storedOk( $d ) ) {
			return;
		}
		self::$ok[ $d->id ] = false;
		self::save(
			$d,
			array(
				'ok'    => false,
				'error' => substr( $error, 0, 200 ),
				'at'    => time(),
			)
		);
	}

	/**
	 * Record a successful write after a failure.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 */
	public static function writeRecovered( ProductDescriptor $d ): void {
		if ( self::storedOk( $d ) ) {
			return;
		}
		self::$ok[ $d->id ] = true;
		self::save(
			$d,
			array(
				'ok'    => true,
				'error' => '',
			)
		);
	}

	/**
	 * Whether the stored state says the log is writable (read once per request).
	 *
	 * @param ProductDescriptor $d Product.
	 * @return bool
	 */
	private static function storedOk( ProductDescriptor $d ): bool {
		if ( ! isset( self::$ok[ $d->id ] ) ) {
			self::$ok[ $d->id ] = (bool) self::get( $d )['ok'];
		}
		return self::$ok[ $d->id ];
	}

	/**
	 * Remember that the ring cleanup trimmed the log (a Site Health hint for CAPPED_HINT_S after the last trim). The time
	 * is refreshed at most once a day.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 */
	public static function noteCapped( ProductDescriptor $d ): void {
		if ( (int) self::get( $d )['capped_at'] < time() - DAY_IN_SECONDS ) {
			self::save( $d, array( 'capped_at' => time() ) );
		}
	}

	/**
	 * Migration failure: the affected modules disable themselves. When and how often the same target failed is kept
	 * for the Migrator's retry pause.
	 *
	 * @param ProductDescriptor $d      Product.
	 * @param string            $error  Message.
	 * @param string            $target Schema the migration aimed for.
	 * @return void
	 */
	public static function migrationFailed( ProductDescriptor $d, string $error, string $target = '' ): void {
		$h = self::get( $d );
		self::save(
			$d,
			array(
				'migration_error'     => substr( $error, 0, 200 ),
				'migration_target'    => $target,
				'migration_failed_at' => time(),
				'migration_failures'  => '' !== $h['migration_error'] && $target === $h['migration_target'] ? (int) $h['migration_failures'] + 1 : 1,
			)
		);
	}

	/**
	 * Clear a recorded migration failure.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 */
	public static function clearMigrationFailure( ProductDescriptor $d ): void {
		if ( '' !== self::get( $d )['migration_error'] ) {
			self::save(
				$d,
				array(
					'migration_error'     => '',
					'migration_target'    => '',
					'migration_failed_at' => 0,
					'migration_failures'  => 0,
				)
			);
		}
	}

	/**
	 * Forget in-request state (tests).
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$ok = array();
	}

	/**
	 * Merge and store.
	 *
	 * @param ProductDescriptor $d       Product.
	 * @param array             $changes Changes.
	 * @return void
	 */
	private static function save( ProductDescriptor $d, array $changes ): void {
		try {
			// Merge into the stored value, not this request's cached copy: another request may have written meanwhile.
			$name = $d->prefix . 'log_health';
			wp_cache_delete( $name, 'options' );
			$not = wp_cache_get( 'notoptions', 'options' );
			if ( is_array( $not ) && isset( $not[ $name ] ) ) {
				unset( $not[ $name ] );
				wp_cache_set( 'notoptions', $not, 'options' );
			}
			update_option( $name, array_merge( self::get( $d ), $changes ), false );
		} catch ( \Throwable $e ) {
			unset( $e ); // Nothing sensible left to do when even options fail.
		}
	}

	/**
	 * Site Health test result for a product.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return array
	 */
	public static function siteHealthResult( ProductDescriptor $d ): array {
		$h      = self::get( $d );
		$name   = $d->displayName();
		$result = array(
			/* translators: %s: product name */
			'label'       => sprintf( __( 'The %s activity log is writable', 'catalogrelay' ), $name ),
			'status'      => 'good',
			'badge'       => array(
				'label' => 'Rotosix',
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html__( 'Events are being recorded.', 'catalogrelay' ) . '</p>',
			'actions'     => '',
			'test'        => $d->prefix . 'log_health',
		);
		if ( ! $h['ok'] || '' !== $h['migration_error'] ) {
			/* translators: %s: product name */
			$result['label']       = sprintf( __( 'The %s activity log is not writable', 'catalogrelay' ), $name );
			$result['status']      = 'critical';
			$result['description'] = '<p>' . esc_html( '' !== $h['migration_error'] ? $h['migration_error'] : $h['error'] ) . '</p>';
		} elseif ( (int) $h['capped_at'] > time() - self::CAPPED_HINT_S ) {
			/* translators: %s: product name */
			$result['label']       = sprintf( __( 'The %s activity log reached its row limit and old entries were removed', 'catalogrelay' ), $name );
			$result['status']      = 'recommended';
			$result['description'] = '<p>' . esc_html__( 'The oldest log entries were trimmed to stay under the configured row limit.', 'catalogrelay' ) . '</p>';
		}
		return $result;
	}
}
