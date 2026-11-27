<?php
/**
 * Retention of jobs and job_items (design 4.6).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Jobs;

use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;
use Rotosix\CatalogRelay\Vendor\Core\Loader\Schema;

/**
 * job_items are deleted 30 days after the job reached a terminal state; the jobs row itself after jobRetentionDays (at least 30).
 * A pass empties at most PASS_JOBS jobs within its time budget; when it stops early, a single follow-up event continues a
 * minute later (its own hook: the daily event is always scheduled).
 */
final class JobsCleanup {

	const ITEM_DAYS = 30;
	const BATCH     = 1000;
	const BUDGET_S  = 8.0;
	const PASS_JOBS = 200;

	/**
	 * Cron hook.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return string
	 */
	public static function hook( ProductDescriptor $d ): string {
		return $d->prefix . 'core_job_cleanup';
	}

	/**
	 * Cron hook of the single follow-up event that continues a pass cut short by its time budget or its job limit.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return string
	 */
	public static function continueHook( ProductDescriptor $d ): string {
		return $d->prefix . 'core_job_cleanup_continue';
	}

	/**
	 * Run the cleanup.
	 *
	 * @param ProductDescriptor $d    Product.
	 * @param array             $opts now (Unix time), budget_s.
	 * @return array {items:int, jobs:int}
	 */
	public static function run( ProductDescriptor $d, array $opts = array() ): array {
		global $wpdb;
		$jobs      = Schema::table( $d, 'jobs' );
		$items     = Schema::table( $d, 'job_items' );
		$now       = isset( $opts['now'] ) ? (int) $opts['now'] : time();
		$budget    = isset( $opts['budget_s'] ) ? (float) $opts['budget_s'] : self::BUDGET_S;
		$started   = microtime( true );
		$terminal  = "'" . implode( "','", Job::TERMINAL ) . "'"; // Constants, not user input.
		$cut_items = gmdate( 'Y-m-d H:i:s', $now - self::ITEM_DAYS * DAY_IN_SECONDS );
		$cut_jobs  = gmdate( 'Y-m-d H:i:s', $now - max( self::ITEM_DAYS, (int) $d->jobRetentionDays ) * DAY_IN_SECONDS );
		$out       = array(
			'items' => 0,
			'jobs'  => 0,
		);
		// Only jobs that still have items: the rows of emptied jobs stay until jobRetentionDays and would take every place.
		$ids  = (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE status IN ({$terminal}) AND finished_at < %s AND EXISTS (SELECT 1 FROM %i WHERE job_id = %i.id) ORDER BY id LIMIT %d", $jobs, $cut_items, $items, $jobs, self::PASS_JOBS ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$more = count( $ids ) >= self::PASS_JOBS;
		foreach ( $ids as $id ) {
			do {
				$n             = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE job_id = %d LIMIT %d', $items, (int) $id, self::BATCH ) );
				$out['items'] += $n;
				if ( microtime( true ) - $started >= $budget ) {
					$more = true;
					break 2;
				}
			} while ( self::BATCH === $n );
		}
		$out['jobs'] = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE status IN ({$terminal}) AND finished_at < %s AND NOT EXISTS (SELECT 1 FROM %i WHERE job_id = %i.id)", $jobs, $cut_jobs, $items, $jobs ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $more && ! wp_next_scheduled( self::continueHook( $d ) ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::continueHook( $d ) );
		}
		return $out;
	}
}
