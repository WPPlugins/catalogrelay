<?php
/**
 * Stuck job watchdog (design 5.3).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Jobs;

use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;
use Rotosix\CatalogRelay\Vendor\Core\Loader\Schema;
use Rotosix\CatalogRelay\Vendor\Core\Log\Logger;

/**
 * Every five minutes: re-queue running jobs whose lease expired (their worker died) and queued group heads that have no
 * pending Action Scheduler action (for example after the plugin was deactivated and reactivated).
 */
final class Watchdog {

	/**
	 * Cron hook.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return string
	 */
	public static function hook( ProductDescriptor $d ): string {
		return $d->prefix . 'core_job_watchdog';
	}

	/**
	 * Run once.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return int Number of jobs re-queued.
	 */
	public static function run( ProductDescriptor $d ): int {
		global $wpdb;
		if ( '' !== Scheduler::status() ) {
			return 0;
		}
		$table = Schema::table( $d, 'jobs' );
		$count = 0;
		$stuck = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE status = 'running' AND lock_expires < UNIX_TIMESTAMP() ORDER BY id LIMIT 50", $table ) );
		// Only the head of an exclusive group can start; picked in SQL, so a long queue of one group hides no other head.
		$heads = $wpdb->get_col( $wpdb->prepare( "SELECT j.id FROM %i j WHERE j.status = 'queued' AND (j.exclusive_group = '' OR NOT EXISTS (SELECT 1 FROM %i k WHERE k.exclusive_group = j.exclusive_group AND k.status = 'queued' AND (k.queue_seq < j.queue_seq OR (k.queue_seq = j.queue_seq AND k.id < j.id)))) ORDER BY j.queue_seq, j.id LIMIT 100", $table, $table ) );
		$ids   = array_merge( array_map( 'intval', (array) $stuck ), array_map( 'intval', (array) $heads ) );
		foreach ( array_unique( $ids ) as $id ) {
			if ( ! Scheduler::driver()->hasPending( Scheduler::hook( $d ), array( $id ), Scheduler::group( $d ) ) && Scheduler::enqueue( $d, $id ) ) {
				++$count;
			}
		}
		if ( $count > 0 ) {
			Logger::log(
				Logger::INFO,
				'job.watchdog',
				array(
					'object_type' => 'job',
					'context'     => array( 'requeued' => $count ),
				)
			); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
		}
		return $count;
	}
}
