<?php
/**
 * Inline job advancement (design 5.2, v1.1 Q4).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Jobs;

use Rotosix\CatalogRelay\Vendor\Core\Loader\Container;
use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;

/**
 * Runs chunks of a job inside the current request, with the same lease, fence and admission rules as Action Scheduler.
 * Also the "advance in the page" entry when Action Scheduler stalls (maxChunks = 1) and the driver of CLI --wait (budgetS = 0).
 */
final class InlineDriver {

	/**
	 * Advance a job of the bound product.
	 *
	 * @param int $jobId     Job.
	 * @param int $budgetS   Seconds; 0 = unlimited, honoured only under WP-CLI.
	 * @param int $maxChunks 0 = unlimited.
	 * @return InlineResult
	 */
	public static function advance( int $jobId, int $budgetS = 8, int $maxChunks = 0 ): InlineResult {
		return self::advanceFor( Container::requireCurrent(), $jobId, $budgetS, $maxChunks );
	}

	/**
	 * Advance a job of a product.
	 *
	 * @param ProductDescriptor $d         Product.
	 * @param int               $jobId     Job.
	 * @param int               $budgetS   Seconds.
	 * @param int               $maxChunks Chunk limit.
	 * @return InlineResult
	 */
	public static function advanceFor( ProductDescriptor $d, int $jobId, int $budgetS = 8, int $maxChunks = 0 ): InlineResult {
		$engine    = new Engine( $d );
		$cli       = defined( 'WP_CLI' ) && WP_CLI;
		$max_exec  = (int) ini_get( 'max_execution_time' );
		$max_exec  = $max_exec > 0 ? $max_exec : 30;
		$unlimited = $cli && $budgetS <= 0;
		$budget    = $budgetS > 0 ? (float) min( $budgetS, (int) floor( $max_exec / 2 ) ) : 8.0;
		$start     = microtime( true );
		$chunks    = 0;
		$state     = '';
		while ( true ) {
			$began = microtime( true );
			$out   = $engine->run( $jobId, array( 'schedule' => false ) );
			$last  = microtime( true ) - $began;
			$state = $out['state'];
			if ( ! in_array( $state, array( 'denied', 'busy', 'not_runnable', 'lease_lost' ), true ) ) {
				++$chunks;
			}
			if ( 'ran' !== $state ) {
				break;
			}
			if ( $maxChunks > 0 && $chunks >= $maxChunks ) {
				break;
			}
			if ( ! $unlimited && ( microtime( true ) - $start ) + $last > $budget ) {
				break;
			}
		}
		$job    = JobStore::find( $d, $jobId );
		$status = $job ? $job->status : 'missing';
		$handed = false;
		if ( $job && in_array( $status, array( Job::QUEUED, Job::RUNNING ), true ) ) {
			$next = 'waiting' === $state ? JobStore::nextRetryAt( $d, $jobId ) : 0;
			if ( $next > time() ) {
				$handed = Scheduler::enqueueAt( $d, $jobId, $next );
			} elseif ( 'busy' !== $state && 'lease_lost' !== $state ) {
				$handed = Scheduler::enqueue( $d, $jobId );
			}
		}
		return new InlineResult( $status, $chunks, microtime( true ) - $start, $handed, $state );
	}
}
