<?php
/**
 * Operations shared by the REST routes and the CLI commands (CORE-FR-007).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Api;

use Rotosix\CatalogRelay\Vendor\Core\Exception\ApiError;
use Rotosix\CatalogRelay\Vendor\Core\Exception\PlanRejected;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\InlineDriver;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\Job;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\JobControl;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\JobProgressService;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\JobStore;
use Rotosix\CatalogRelay\Vendor\Core\Ledger\LedgerService;
use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;
use Rotosix\CatalogRelay\Vendor\Core\Plan\PlanExecutor;
use Rotosix\CatalogRelay\Vendor\Core\Plan\PlanPreview;
use Rotosix\CatalogRelay\Vendor\Core\Plan\PlanStore;

/**
 * Thin, transport independent wrappers over the services. They throw (ApiError or the domain exceptions) and
 * never print; ErrorFactory renders the failures.
 */
final class Operations {

	/**
	 * Status a --wait stops at (nothing more will happen without a person).
	 */
	const SETTLED = array( Job::COMPLETED, Job::COMPLETED_WITH_FAILURE, Job::FAILED, Job::CANCELLED, Job::PAUSED, Job::NEEDS_MANUAL );

	/**
	 * Longest sleep of a --wait between two status checks while there is nothing to drive (seconds).
	 */
	const IDLE_SLICE_S = 5;

	/**
	 * A --wait gives up after this many memory exits in a row: this process stays over the threshold, and only another
	 * process (the queue) can go on with the job.
	 */
	const MEMORY_EXITS = 3;

	/**
	 * Progress of a job (AC-003-11 shape).
	 *
	 * @param ProductDescriptor $d  Product.
	 * @param int               $id Job.
	 * @return array
	 * @throws ApiError When the job does not exist.
	 */
	public static function jobStatus( ProductDescriptor $d, int $id ): array {
		$p = JobProgressService::get( $d, $id );
		if ( null === $p ) {
			throw new ApiError( 'job_not_found', __( 'Job not found.', 'catalogrelay' ), 404 );
		}
		return $p;
	}

	/**
	 * Pause, resume, cancel or recover a job; returns the new progress.
	 *
	 * @param ProductDescriptor $d      Product.
	 * @param int               $id     Job.
	 * @param string            $action pause|resume|cancel|recover.
	 * @return array
	 * @throws ApiError When missing or the action does not apply.
	 */
	public static function jobControl( ProductDescriptor $d, int $id, string $action ): array {
		self::jobStatus( $d, $id );
		if ( ! in_array( $action, array( 'pause', 'resume', 'cancel', 'recover' ), true ) ) {
			throw new ApiError( 'invalid_action', __( 'Unknown job action.', 'catalogrelay' ), 400 );
		}
		if ( ! JobControl::handle( $d, $id, $action ) ) {
			throw new ApiError( 'job_state_conflict', __( 'That action does not apply to the job in its current state.', 'catalogrelay' ), 409 );
		}
		return self::jobStatus( $d, $id );
	}

	/**
	 * Plan summary.
	 *
	 * @param ProductDescriptor $d  Product.
	 * @param int               $id Plan.
	 * @return array
	 * @throws ApiError When missing.
	 */
	public static function planSummary( ProductDescriptor $d, int $id ): array {
		$s = PlanPreview::summaryFor( $d, $id );
		if ( null === $s ) {
			throw new ApiError( 'plan_not_found', __( 'Plan not found.', 'catalogrelay' ), 404 );
		}
		return $s;
	}

	/**
	 * Confirm a plan: starts the execution job and returns at once with its id (AC-007-5). A repeated confirmation of
	 * the same plan (same hash) while it executes answers with the running job instead of a conflict.
	 *
	 * @param ProductDescriptor $d    Product.
	 * @param int               $id   Plan.
	 * @param string            $hash Plan hash the caller saw.
	 * @return array {job_id, status}
	 * @throws PlanRejected When the plan cannot be confirmed.
	 */
	public static function planConfirm( ProductDescriptor $d, int $id, string $hash ): array {
		try {
			$job = PlanExecutor::confirmFor( $d, $id, $hash );
		} catch ( PlanRejected $e ) {
			$plan = 'not_ready' === $e->reason() ? PlanStore::find( $d, $id ) : null;
			if ( ! $plan || PlanStore::EXECUTING !== $plan['status'] || (int) $plan['exec_job_id'] < 1 || ! hash_equals( (string) $plan['content_hash'], strtolower( $hash ) ) ) {
				throw $e;
			}
			$job = (int) $plan['exec_job_id'];
		}
		return array(
			'job_id' => $job,
			'status' => self::jobStatus( $d, $job )['status'],
		);
	}

	/**
	 * Start rolling a ledger batch back; returns at once with the job id.
	 *
	 * @param ProductDescriptor $d  Product.
	 * @param int               $id Batch.
	 * @return array {job_id, status}
	 */
	public static function ledgerRollback( ProductDescriptor $d, int $id ): array {
		$job = ( new LedgerService( $d ) )->rollbackBatch( $id );
		return array(
			'job_id' => $job,
			'status' => self::jobStatus( $d, $job )['status'],
		);
	}

	/**
	 * Drive a job in this process until it settles (CLI --wait; uses the inline driver, so it also works while the
	 * queue is stalled).
	 *
	 * @param ProductDescriptor $d        Product.
	 * @param int               $jobId    Job.
	 * @param int               $timeoutS Give up after this many seconds (0 = never; the job runs with no time limit
	 *                                    under WP-CLI). With a timeout the job is driven in slices that end within it
	 *                                    (plus at most one chunk).
	 * @return array Final progress.
	 * @throws ApiError On timeout (`wait_timeout`), when this process stays over the memory threshold (`wait_memory`)
	 *                  or for a missing job; the job itself keeps its state and goes on in the background.
	 */
	public static function wait( ProductDescriptor $d, int $jobId, int $timeoutS = 0 ): array {
		$start  = time();
		$until  = 0; // Nothing to drive before this time; only the status is checked meanwhile.
		$memory = 0; // Memory exits in a row.
		while ( true ) {
			$p = self::jobStatus( $d, $jobId );
			if ( in_array( $p['status'], self::SETTLED, true ) ) {
				return $p;
			}
			$left = $timeoutS > 0 ? $timeoutS - ( time() - $start ) : PHP_INT_MAX;
			if ( $left <= 0 ) {
				throw new ApiError( 'wait_timeout', __( 'The job did not finish in time; it keeps running in the background.', 'catalogrelay' ), 408 );
			}
			if ( $until > time() ) {
				sleep( (int) min( self::IDLE_SLICE_S, $until - time(), $left ) );
				continue;
			}
			$r      = InlineDriver::advanceFor( $d, $jobId, $timeoutS > 0 ? (int) $left : 0 );
			$memory = 'memory' === $r->state ? $memory + 1 : 0;
			if ( $memory >= self::MEMORY_EXITS ) {
				throw new ApiError( 'wait_memory', __( 'This process does not have enough memory to run the job; it keeps running in the background.', 'catalogrelay' ), 503 );
			}
			if ( 'waiting' === $r->state ) {
				$until = JobStore::nextRetryAt( $d, $jobId ); // Only retries are left and none is due yet.
			} elseif ( in_array( $r->state, array( 'memory', 'error', 'denied', 'not_runnable' ), true ) ) {
				// Over the memory threshold (another worker may go on), a database error (do not replay the chunk at once),
				// another job of the exclusive group goes first, or the job cannot run here: check again in a while.
				$until = time() + self::IDLE_SLICE_S;
			}
			if ( $until <= time() && $r->elapsed_s < 0.2 ) {
				usleep( 200000 ); // Another worker holds the lease.
			}
		}
	}

	/**
	 * Process exit code for a final job status.
	 *
	 * @param string $status Job status.
	 * @return int
	 */
	public static function exitCode( string $status ): int {
		switch ( $status ) {
			case Job::COMPLETED:
				return 0;
			case Job::COMPLETED_WITH_FAILURE:
				return 2;
			case Job::CANCELLED:
				return 3;
			case Job::PAUSED:
				return 4;
			default:
				return 1;
		}
	}
}
