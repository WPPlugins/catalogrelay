<?php
/**
 * Action Scheduler health (P09-FR-013 AC3).
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Job;

use Rotosix\CatalogRelay\Vendor\Core\Jobs\Job;

/**
 * The queue is "stalled" when the oldest pending import action is more than five minutes overdue and nothing is running.
 * The UI then warns and offers "advance in the page", which runs one chunk inside the admin request.
 */
final class AsHealth {

	const OVERDUE_S = 300;

	/**
	 * Whether the queue is stalled.
	 *
	 * @return bool
	 */
	public static function stalled(): bool {
		if ( defined( 'ROTOSIX_TESTING' ) && ROTOSIX_TESTING ) {
			$forced = apply_filters( 'catalogrelay_as_stalled', null );
			if ( null !== $forced ) {
				return (bool) $forced;
			}
		}
		$cached = get_transient( 'catalogrelay_as_stalled' );
		if ( false !== $cached ) {
			return '1' === $cached;
		}
		$stalled = self::probe();
		set_transient( 'catalogrelay_as_stalled', $stalled ? '1' : '0', 30 );
		return $stalled;
	}

	/**
	 * Look at the Action Scheduler tables. The dates are compared in the query: the chunk runs are async actions, whose
	 * schedule object has no date (Action Scheduler stores the time they were queued in the table). A run left
	 * "in-progress" by a killed worker for longer than the overdue time does not count as running (Action Scheduler resets
	 * it only when a queue runner starts, which is what is missing).
	 *
	 * @return bool
	 */
	private static function probe(): bool {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return true;
		}
		$since = time() - self::OVERDUE_S;
		if ( 0 !== count(
			as_get_scheduled_actions(
				array(
					'group'            => 'catalogrelay_jobs',
					'status'           => 'in-progress',
					'modified'         => $since,
					'modified_compare' => '>=',
					'per_page'         => 1,
				),
				'ids'
			)
		) ) {
			return false;
		}
		return 0 !== count(
			as_get_scheduled_actions(
				array(
					'group'        => 'catalogrelay_jobs',
					'status'       => 'pending',
					'date'         => $since,
					'date_compare' => '<',
					'per_page'     => 1,
				),
				'ids'
			)
		);
	}

	/**
	 * Add the queue state to the progress record of a job (filter catalogrelay_core_job_progress).
	 *
	 * @param array $progress Progress.
	 * @param Job   $job      Job.
	 * @return array
	 */
	public static function decorate( $progress, $job ) {
		if ( is_array( $progress ) && $job instanceof Job && in_array( $job->status, array( Job::QUEUED, Job::RUNNING ), true ) ) {
			$progress['as_stalled'] = self::stalled();
		}
		return $progress;
	}
}
