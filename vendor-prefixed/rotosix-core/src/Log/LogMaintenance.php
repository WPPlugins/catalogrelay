<?php
/**
 * Retention and ring cleanup.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Log;

use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;
use Rotosix\CatalogRelay\Vendor\Core\Loader\Schema;

/**
 * Time-based retention (daily WP-Cron) and row-count ring cleanup (sampled on insert).
 * Both delete in batches of 1000 rows with a time budget and resume safely after being killed.
 */
final class LogMaintenance {

	const BATCH    = 1000;
	const BUDGET_S = 8.0;

	/**
	 * Depth of open transactions announced through holdTrims().
	 *
	 * @var int
	 */
	private static $held = 0;

	/**
	 * Products whose sampled cap check came up while trims were held.
	 *
	 * @var array<string,ProductDescriptor>
	 */
	private static $pending = array();

	/**
	 * Cron hook name of the cleanup task.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return string
	 */
	public static function hook( ProductDescriptor $d ): string {
		return $d->prefix . 'core_log_cleanup';
	}

	/**
	 * Cron hook of the single follow-up event that continues a deletion cut short by the time budget (its own hook: the
	 * daily event is always scheduled, so a guard on that hook would never add the follow-up).
	 *
	 * @param ProductDescriptor $d Product.
	 * @return string
	 */
	public static function continueHook( ProductDescriptor $d ): string {
		return $d->prefix . 'core_log_cleanup_continue';
	}

	/**
	 * Follow-up run: finish the retention cleanup, then the row cap trim (both resume with what is left).
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 */
	public static function resume( ProductDescriptor $d ): void {
		$opts   = array( 'continuation' => true );
		$result = self::cleanup( $d, $opts );
		if ( $result['done'] && $d->logPolicy()->ring ) {
			self::enforceCap( $d, $opts );
		}
	}

	/**
	 * Hold the sampled cap trims while the caller has a database transaction open: a trim would run its DELETEs (up to
	 * the time budget) inside the caller's transaction and keep its locks. Every call needs a releaseTrims().
	 *
	 * @return void
	 */
	public static function holdTrims(): void {
		++self::$held;
	}

	/**
	 * End a holdTrims(); the last one runs the cap checks that came up meanwhile. Never throws.
	 *
	 * @return void
	 */
	public static function releaseTrims(): void {
		self::$held = max( 0, self::$held - 1 );
		if ( self::$held > 0 ) {
			return;
		}
		$pending       = self::$pending;
		self::$pending = array();
		foreach ( $pending as $d ) {
			try {
				self::enforceCap( $d );
			} catch ( \Throwable $e ) {
				unset( $e ); // Like a failed sampled check: the next insert checks again.
			}
		}
	}

	/**
	 * Delete events older than the retention period.
	 *
	 * Options: batch (rows per DELETE), budget_s, sleep_us (pause between batches), now (Unix time), after_batch (callable),
	 * continuation (true in the follow-up run: a DELETE that fails before deleting anything is then not retried again).
	 *
	 * @param ProductDescriptor $d    Product.
	 * @param array             $opts Options.
	 * @return array {deleted:int, done:bool}
	 */
	public static function cleanup( ProductDescriptor $d, array $opts = array() ): array {
		global $wpdb;
		$policy = $d->logPolicy();
		$table  = Schema::table( $d, $policy->table );
		$now    = isset( $opts['now'] ) ? (int) $opts['now'] : time();
		$days   = $policy->retentionDays();
		$cutoff = gmdate( 'Y-m-d H:i:s', $now - $days * DAY_IN_SECONDS );

		$suppress = $wpdb->suppress_errors( true );
		$cut      = $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(id) FROM %i WHERE ts_utc < %s', $table, $cutoff ) );
		$wpdb->suppress_errors( $suppress );
		if ( null === $cut ) {
			return array(
				'deleted' => 0,
				'done'    => true,
			);
		}
		$result = self::deleteUpTo( $d, $table, (int) $cut, $opts );
		if ( $result['deleted'] > 0 ) {
			Logger::log(
				Logger::INFO,
				'log.cleanup',
				array(
					'object_type' => 'log',
					'context'     => array(
						'deleted'        => $result['deleted'],
						'retention_days' => $days,
						'done'           => $result['done'],
					),
				)
			);
		}
		return $result;
	}

	/**
	 * Number of events a shorter retention period would delete (for the confirmation prompt).
	 *
	 * @param ProductDescriptor $d    Product.
	 * @param int               $days Proposed retention in days.
	 * @return int
	 */
	public static function countOlderThan( ProductDescriptor $d, int $days ): int {
		global $wpdb;
		$table  = Schema::table( $d, $d->logPolicy()->table );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ts_utc < %s', $table, $cutoff ) );
	}

	/**
	 * Settings "impact" callback factory for a retention-days field: warns when shortening deletes records.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return callable( mixed $new, mixed $old ): ?string
	 */
	public static function retentionImpact( ProductDescriptor $d ): callable {
		return static function ( $new, $old ) use ( $d ) {
			if ( (int) $new <= 0 || (int) $new >= (int) $old ) {
				return null;
			}
			return LogMaintenance::deleteMessage( LogMaintenance::countOlderThan( $d, (int) $new ) );
		};
	}

	/**
	 * Number of events a lower row cap would delete: what enforceCap() removes once the table exceeds the cap.
	 *
	 * @param ProductDescriptor $d   Product.
	 * @param int               $cap Proposed cap.
	 * @return int
	 */
	public static function countOverCap( ProductDescriptor $d, int $cap ): int {
		global $wpdb;
		$table = Schema::table( $d, $d->logPolicy()->table );
		$span  = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) AS n FROM %i', $table ), ARRAY_A );
		if ( ! $span || (int) $span['n'] <= $cap ) {
			return 0;
		}
		return max( 0, (int) $span['n'] - (int) floor( 0.9 * $cap ) );
	}

	/**
	 * Settings "impact" callback factory for a row-cap field of a ring log: warns when lowering the cap deletes records.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return callable( mixed $new, mixed $old ): ?string
	 */
	public static function capImpact( ProductDescriptor $d ): callable {
		return static function ( $new, $old ) use ( $d ) {
			if ( (int) $new <= 0 || (int) $new >= (int) $old || ! $d->logPolicy()->ring ) {
				return null;
			}
			return LogMaintenance::deleteMessage( LogMaintenance::countOverCap( $d, (int) $new ) );
		};
	}

	/**
	 * Confirmation text for an impact callback.
	 *
	 * @param int $n Records that would be deleted.
	 * @return string|null Null when nothing would be deleted.
	 */
	public static function deleteMessage( int $n ): ?string {
		if ( $n <= 0 ) {
			return null;
		}
		/* translators: %s: number of log records */
		return sprintf( _n( 'This will permanently delete %s log record.', 'This will permanently delete %s log records.', $n, 'catalogrelay' ), number_format_i18n( $n ) );
	}

	/**
	 * Sampled row-cap check after an insert.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 */
	public static function maybeEnforceCap( ProductDescriptor $d ): void {
		$policy = $d->logPolicy();
		if ( ! $policy->ring ) {
			return;
		}
		$sample = (int) apply_filters( $d->prefix . 'core_log_cap_sample', $policy->ringSample );
		if ( $sample > 1 && 1 !== wp_rand( 1, $sample ) ) {
			return;
		}
		if ( self::$held > 0 ) {
			self::$pending[ $d->id ] = $d; // Runs after the caller's transaction ended.
			return;
		}
		self::enforceCap( $d );
	}

	/**
	 * Trim the oldest rows down to 90% of the cap when the row count exceeds it. The id span is only a cheap upper bound
	 * (ids burned by merged duplicates and deleted rows widen it), so a span over the cap is confirmed by a probe.
	 *
	 * @param ProductDescriptor $d    Product.
	 * @param array             $opts Options as in cleanup().
	 * @return int Rows deleted.
	 */
	public static function enforceCap( ProductDescriptor $d, array $opts = array() ): int {
		global $wpdb;
		$policy = $d->logPolicy();
		$table  = Schema::table( $d, $policy->table );
		$cap    = $policy->maxRows();
		$span   = $wpdb->get_row( $wpdb->prepare( 'SELECT MIN(id) AS mn, MAX(id) AS mx FROM %i', $table ), ARRAY_A );
		if ( ! $span || null === $span['mn'] ) {
			return 0;
		}
		$estimate = (int) $span['mx'] - (int) $span['mn'] + 1;
		if ( $estimate <= $cap ) {
			return 0;
		}
		if ( null === $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i ORDER BY id DESC LIMIT 1 OFFSET %d', $table, $cap ) ) ) {
			return 0; // At most $cap rows.
		}
		$keep = (int) floor( 0.9 * $cap );
		$cut  = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i ORDER BY id DESC LIMIT 1 OFFSET %d', $table, $keep ) );
		if ( null === $cut ) {
			return 0;
		}
		$result = self::deleteUpTo( $d, $table, (int) $cut, $opts );
		if ( $result['deleted'] > 0 ) {
			LogHealth::noteCapped( $d );
		}
		return $result['deleted'];
	}

	/**
	 * Delete rows with id <= $cut in batches, within the time budget; schedule a continuation when unfinished.
	 *
	 * @param ProductDescriptor $d     Product.
	 * @param string            $table Table.
	 * @param int               $cut   Highest id to delete.
	 * @param array             $opts  Options as in cleanup().
	 * @return array {deleted:int, done:bool}
	 */
	private static function deleteUpTo( ProductDescriptor $d, string $table, int $cut, array $opts ): array {
		global $wpdb;
		$batch   = isset( $opts['batch'] ) ? max( 1, (int) $opts['batch'] ) : self::BATCH;
		$budget  = isset( $opts['budget_s'] ) ? (float) $opts['budget_s'] : self::BUDGET_S;
		$sleep   = isset( $opts['sleep_us'] ) ? (int) $opts['sleep_us'] : 50000;
		$started = microtime( true );
		$deleted = 0;
		$done    = false;
		$failed  = false;
		while ( true ) {
			$n = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id <= %d ORDER BY id LIMIT %d', $table, $cut, $batch ) );
			if ( ! is_int( $n ) ) {
				$failed = true; // Lock wait, deadlock, lost connection: not done, the follow-up run retries.
				break;
			}
			if ( $n < $batch ) {
				$deleted += $n;
				$done     = true;
				break;
			}
			$deleted += $n;
			if ( isset( $opts['after_batch'] ) && is_callable( $opts['after_batch'] ) ) {
				call_user_func( $opts['after_batch'], $deleted );
			}
			if ( microtime( true ) - $started >= $budget ) {
				break;
			}
			if ( $sleep > 0 ) {
				usleep( $sleep );
			}
		}
		// A follow-up run that fails before deleting anything leaves the rest to the next daily run (no retry loop).
		if ( ! $done && ! ( $failed && 0 === $deleted && ! empty( $opts['continuation'] ) ) ) {
			$hook = self::continueHook( $d );
			if ( ! wp_next_scheduled( $hook ) ) {
				wp_schedule_single_event( time() + 60, $hook );
			}
		}
		return array(
			'deleted' => $deleted,
			'done'    => $done,
		);
	}
}
