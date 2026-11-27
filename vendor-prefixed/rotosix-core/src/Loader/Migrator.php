<?php
/**
 * Schema migrations.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Loader;

use Rotosix\CatalogRelay\Vendor\Core\Log\LogHealth;

/**
 * Creates/updates the library tables with dbDelta and runs the product's application migrations.
 * State lives in the autoloaded option {prefix}db_version = {core:int, app:int, at:ts}.
 */
final class Migrator {

	const LOCK_TTL = 300;

	/**
	 * Pause (seconds) before the first automatic retry of a failed migration; it doubles with every failure of the same
	 * target, up to BACKOFF_MAX.
	 */
	const BACKOFF_MIN = 60;

	const BACKOFF_MAX = 3600;

	/**
	 * Name of the version option.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return string
	 */
	public static function versionOption( ProductDescriptor $d ): string {
		return $d->prefix . 'db_version';
	}

	/**
	 * Whether the stored version is behind the code.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return bool
	 */
	public static function needsMigration( ProductDescriptor $d ): bool {
		$v = get_option( self::versionOption( $d ) );
		return ! is_array( $v ) || (int) ( $v['core'] ?? 0 ) < Schema::CORE_REV || (int) ( $v['app'] ?? 0 ) < $d->appSchema;
	}

	/**
	 * Migrate when needed and the request context allows it (admin, cron, CLI; never the front end). After a failure
	 * the automatic attempts pause for a while; activation and WP-CLI always try.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return bool Whether the tables are ready for use.
	 */
	public static function ensure( ProductDescriptor $d ): bool {
		if ( ! self::needsMigration( $d ) ) {
			return true;
		}
		if ( ! self::contextAllowsMigration() || self::backingOff( $d ) ) {
			return false;
		}
		return self::migrate( $d );
	}

	/**
	 * Admin, cron and WP-CLI requests may migrate.
	 *
	 * @return bool
	 */
	public static function contextAllowsMigration(): bool {
		return is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI );
	}

	/**
	 * Whether automatic attempts pause after recent failures to reach the same target (a new target is tried at once).
	 *
	 * @param ProductDescriptor $d Product.
	 * @return bool
	 */
	private static function backingOff( ProductDescriptor $d ): bool {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return false;
		}
		$h = LogHealth::get( $d );
		if ( '' === $h['migration_error'] || self::target( $d ) !== $h['migration_target'] ) {
			return false;
		}
		$wait = min( self::BACKOFF_MAX, self::BACKOFF_MIN << min( max( 0, (int) $h['migration_failures'] - 1 ), 10 ) );
		return time() < (int) $h['migration_failed_at'] + $wait;
	}

	/**
	 * Schema a migration aims for.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return string
	 */
	private static function target( ProductDescriptor $d ): string {
		return Schema::CORE_REV . ':' . $d->appSchema;
	}

	/**
	 * Create/upgrade library tables for the declared modules via dbDelta.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return array dbDelta messages keyed by table suffix.
	 */
	public static function createTables( ProductDescriptor $d ): array {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$out = array();
		foreach ( Schema::statements( $d, $wpdb->get_charset_collate() ) as $suffix => $sql ) {
			$out[ $suffix ] = dbDelta( $sql );
		}
		return $out;
	}

	/**
	 * Run the migration under the {prefix}migrating lock.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return bool Success.
	 */
	public static function migrate( ProductDescriptor $d ): bool {
		$token = self::lock( $d );
		if ( '' === $token ) {
			return false;
		}
		try {
			$planned = self::createTables( $d );
			foreach ( Schema::tableNames( $d ) as $table ) {
				if ( ! self::tableExists( $table ) ) {
					throw new \RuntimeException( 'Table missing after dbDelta: ' . $table );
				}
			}
			self::assertApplied( $d, $planned );
			$token = self::renew( $d, $token );
			if ( '' === $token ) {
				return false; // This run outlived LOCK_TTL and another request took over: it continues from the stored step.
			}
			$stored = get_option( self::versionOption( $d ) );
			// A declared table that is gone (dropped by hand, partial restore) makes every step run again: steps are idempotent.
			$app = is_array( $stored ) && ! self::declaredTableMissing( $d ) ? (int) ( $stored['app'] ?? 0 ) : 0;
			ksort( $d->migrations );
			foreach ( $d->migrations as $step => $callback ) {
				if ( (int) $step <= $app || (int) $step > $d->appSchema ) {
					continue;
				}
				call_user_func( $callback, $d );
				$token = self::renew( $d, $token );
				if ( '' === $token ) {
					return false; // Taken over meanwhile: the new owner runs this step again rather than this run storing it.
				}
				$app = (int) $step;
				self::store( $d, $app );
			}
			self::store( $d, max( $app, $d->appSchema ) );
			self::unlock( $d, $token );
			LogHealth::clearMigrationFailure( $d );
			return true;
		} catch ( \Throwable $e ) {
			if ( self::owns( $d, $token ) ) { // Only the owner reports: a request that took over may still succeed.
				self::unlock( $d, $token );
				LogHealth::migrationFailed( $d, '' !== $e->getMessage() ? $e->getMessage() : get_class( $e ), self::target( $d ) );
			}
			return false;
		}
	}

	/**
	 * Throw when dbDelta planned a column or index that is still missing afterwards (dbDelta ignores failed ALTERs), so
	 * that the version is not stored. Only additions are checked: the design allows nothing else (4.7).
	 *
	 * @param ProductDescriptor $d       Product.
	 * @param array             $planned Output of createTables().
	 * @return void
	 * @throws \RuntimeException When an addition did not happen.
	 */
	private static function assertApplied( ProductDescriptor $d, array $planned ): void {
		global $wpdb;
		$statements = Schema::statements( $d, $wpdb->get_charset_collate() );
		foreach ( $planned as $suffix => $messages ) {
			if ( ! isset( $statements[ $suffix ] ) || ! self::additions( (array) $messages ) ) {
				continue;
			}
			$left = self::additions( dbDelta( $statements[ $suffix ], false ) );
			if ( $left ) {
				throw new \RuntimeException( 'Schema change failed: ' . $left[0] );
			}
		}
	}

	/**
	 * The "Added column" / "Added index" messages of a dbDelta result.
	 *
	 * @param array $messages dbDelta messages.
	 * @return string[]
	 */
	private static function additions( array $messages ): array {
		$out = array();
		foreach ( $messages as $message ) {
			if ( 0 === strpos( (string) $message, 'Added ' ) ) {
				$out[] = (string) $message;
			}
		}
		return $out;
	}

	/**
	 * Whether one of the product's declared tables is missing.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return bool
	 */
	private static function declaredTableMissing( ProductDescriptor $d ): bool {
		foreach ( Schema::declaredTableNames( $d ) as $table ) {
			if ( ! self::tableExists( $table ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Take the lock: an INSERT that only one request can win (add_option() upserts), or a compare-and-swap over a lock
	 * older than LOCK_TTL. The value "<time>:<random>" lets only the owner renew or release it.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return string Owner token, '' when another request holds the lock.
	 */
	private static function lock( ProductDescriptor $d ): string {
		global $wpdb;
		$name  = $d->prefix . 'migrating';
		$token = self::token();
		$taken = 1 === $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $wpdb->options, $name, $token, 'off' ) );
		if ( ! $taken ) {
			$held  = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $name ) );
			$taken = is_string( $held ) && (int) $held <= time() - self::LOCK_TTL && self::swap( $name, $held, $token );
		}
		self::forget( $name );
		return $taken ? $token : '';
	}

	/**
	 * Refresh the lock's time (a long run does not look stale).
	 *
	 * @param ProductDescriptor $d     Product.
	 * @param string            $token Current owner token.
	 * @return string New token, '' when the lock is no longer ours.
	 */
	private static function renew( ProductDescriptor $d, string $token ): string {
		$name = $d->prefix . 'migrating';
		$next = self::token();
		$ok   = self::swap( $name, $token, $next );
		self::forget( $name );
		return $ok ? $next : '';
	}

	/**
	 * Whether the lock still holds this owner token.
	 *
	 * @param ProductDescriptor $d     Product.
	 * @param string            $token Owner token.
	 * @return bool
	 */
	private static function owns( ProductDescriptor $d, string $token ): bool {
		global $wpdb;
		return $token === $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $d->prefix . 'migrating' ) );
	}

	/**
	 * Release the lock if it is still ours.
	 *
	 * @param ProductDescriptor $d     Product.
	 * @param string            $token Owner token.
	 * @return void
	 */
	private static function unlock( ProductDescriptor $d, string $token ): void {
		global $wpdb;
		$name = $d->prefix . 'migrating';
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND option_value = %s', $wpdb->options, $name, $token ) );
		self::forget( $name );
	}

	/**
	 * Replace the lock value only if it still is the expected one.
	 *
	 * @param string $name Option name.
	 * @param string $from Expected value.
	 * @param string $to   New value.
	 * @return bool
	 */
	private static function swap( string $name, string $from, string $to ): bool {
		global $wpdb;
		return 1 === $wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s', $wpdb->options, $to, $name, $from ) );
	}

	/**
	 * A fresh lock value: start time (read back with an (int) cast) and a random owner part.
	 *
	 * @return string
	 */
	private static function token(): string {
		return time() . ':' . wp_generate_password( 12, false );
	}

	/**
	 * Drop cached copies of the lock option after a direct write.
	 *
	 * @param string $name Option name.
	 * @return void
	 */
	private static function forget( string $name ): void {
		wp_cache_delete( $name, 'options' );
		$not = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $not ) && isset( $not[ $name ] ) ) {
			unset( $not[ $name ] );
			wp_cache_set( 'notoptions', $not, 'options' );
		}
	}

	/**
	 * Persist the version option (autoload yes).
	 *
	 * @param ProductDescriptor $d   Product.
	 * @param int               $app Application schema step reached.
	 * @return void
	 */
	private static function store( ProductDescriptor $d, int $app ): void {
		update_option(
			self::versionOption( $d ),
			array(
				'core' => Schema::CORE_REV,
				'app'  => $app,
				'at'   => time(),
			),
			true
		);
	}

	/**
	 * Whether a table exists. Compared case-insensitively: with lower_case_table_names=1 the server reports a mixed-case
	 * table prefix in lower case.
	 *
	 * @param string $table Full table name.
	 * @return bool
	 */
	public static function tableExists( string $table ): bool {
		global $wpdb;
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return is_string( $found ) && 0 === strcasecmp( $table, $found );
	}
}
