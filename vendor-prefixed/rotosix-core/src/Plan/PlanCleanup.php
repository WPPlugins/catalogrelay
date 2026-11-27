<?php
/**
 * Plan retention (design 4.6, AC-004-8).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Plan;

use Rotosix\CatalogRelay\Vendor\Core\Jobs\Job;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\JobStore;
use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;
use Rotosix\CatalogRelay\Vendor\Core\Loader\Schema;

/**
 * Unconfirmed plans expire after 24 h; operation details of expired, failed, discarded plans and of executed plans 7 days
 * after execution are deleted (summary kept); the freed size no longer counts against the quota. A plan left executing
 * after its job ended (finish() never ran or failed) is settled from that job.
 */
final class PlanCleanup {

	const BATCH    = 1000;
	const BUDGET_S = 8.0;

	/**
	 * Cron hook.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return string
	 */
	public static function hook( ProductDescriptor $d ): string {
		return $d->prefix . 'core_plan_cleanup';
	}

	/**
	 * Run the cleanup.
	 *
	 * @param ProductDescriptor $d    Product.
	 * @param array             $opts budget_s.
	 * @return array {expired:int, purged:int}
	 */
	public static function run( ProductDescriptor $d, array $opts = array() ): array {
		global $wpdb;
		$plans   = Schema::table( $d, 'plans' );
		$ops     = Schema::table( $d, 'plan_ops' );
		$budget  = isset( $opts['budget_s'] ) ? (float) $opts['budget_s'] : self::BUDGET_S;
		$started = microtime( true );
		$out     = array(
			'expired' => 0,
			'purged'  => 0,
		);
		$stale   = $wpdb->get_results( $wpdb->prepare( "SELECT id, plan_type, status FROM %i WHERE status IN ('building', 'ready') AND expires_at < UTC_TIMESTAMP() ORDER BY id LIMIT 500", $plans ), ARRAY_A );
		foreach ( (array) $stale as $row ) {
			if ( PlanStore::transition( $d, (int) $row['id'], array( (string) $row['status'] ), PlanStore::EXPIRED ) ) {
				++$out['expired'];
			}
		}
		self::settleExecuting( $d );
		// Built plans hold their size from sealing on; a build that failed or expired never got one, so its stored
		// operations are found by their existence.
		$due = $wpdb->get_col( $wpdb->prepare( "SELECT p.id FROM %i p WHERE (p.status IN ('expired', 'failed', 'discarded') OR (p.status = 'executed' AND p.expires_at < UTC_TIMESTAMP())) AND (p.size_bytes > LENGTH(COALESCE(p.summary_json, '')) OR EXISTS (SELECT 1 FROM %i o WHERE o.plan_id = p.id)) ORDER BY p.id LIMIT 100", $plans, $ops ) );
		foreach ( (array) $due as $plan_id ) {
			do {
				$n              = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE plan_id = %d LIMIT %d', $ops, (int) $plan_id, self::BATCH ) );
				$out['purged'] += $n;
				if ( microtime( true ) - $started >= $budget ) {
					return $out;
				}
			} while ( self::BATCH === $n );
			$wpdb->query( $wpdb->prepare( "UPDATE %i SET size_bytes = LENGTH(COALESCE(summary_json, '')) WHERE id = %d", $plans, (int) $plan_id ) );
		}
		return $out;
	}

	/**
	 * Plans still executing although their job ended: the process died between the job's terminal status and finish(), or
	 * finish() failed. finish() records the outcome now (it only acts on an executing plan). A plan without a job (the
	 * confirming request died before it stored one) is failed a day after it stopped being confirmable.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 */
	private static function settleExecuting( ProductDescriptor $d ): void {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.id, p.exec_job_id FROM %i p LEFT JOIN %i j ON j.id = p.exec_job_id WHERE p.status = 'executing' AND (j.status IN ('cancelled', 'completed', 'completed_with_failures', 'failed') OR (j.id IS NULL AND (p.exec_job_id IS NOT NULL OR p.expires_at < %s))) ORDER BY p.id LIMIT 100",
				Schema::table( $d, 'plans' ),
				Schema::table( $d, 'jobs' ),
				gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS )
			),
			ARRAY_A
		);
		foreach ( (array) $rows as $row ) {
			$job = empty( $row['exec_job_id'] ) ? null : JobStore::find( $d, (int) $row['exec_job_id'] );
			if ( ! $job ) {
				$job         = new Job();
				$job->id     = (int) $row['exec_job_id'];
				$job->status = Job::FAILED; // Purged or never created: nothing tells how it ended.
			}
			$job->params['plan_id'] = (int) $row['id'];
			( new PlanExecuteJob( $d ) )->finish( $job, array( 'status' => $job->status ) );
		}
	}
}
