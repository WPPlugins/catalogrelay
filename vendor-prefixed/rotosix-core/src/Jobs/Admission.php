<?php
/**
 * Exclusive group admission (design 6.1).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Jobs;

use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;
use Rotosix\CatalogRelay\Vendor\Core\Loader\Schema;

/**
 * Deterministic FIFO per exclusive group: a job may run only if no other job of the group is "running" (occupancy counts by
 * status, not by lease, so the group stays reserved between chunks) and it is either already running or the queue head.
 * Two racing promoters are sorted out by fence(): the first running job in (queue_seq, id) order keeps the group.
 */
final class Admission {

	/**
	 * May this job run now?
	 *
	 * @param ProductDescriptor $d   Product.
	 * @param Job               $job Job.
	 * @return bool
	 */
	public static function admit( ProductDescriptor $d, Job $job ): bool {
		global $wpdb;
		if ( '' === $job->group ) {
			return true;
		}
		$table = Schema::table( $d, 'jobs' );
		$other = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE exclusive_group = %s AND status = 'running' AND id <> %d LIMIT 1", $table, $job->group, $job->id ) );
		if ( null !== $other ) {
			return false;
		}
		if ( Job::RUNNING === $job->status ) {
			return true;
		}
		$head = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE exclusive_group = %s AND status = 'queued' ORDER BY queue_seq, id LIMIT 1", $table, $job->group ) );
		return (int) $head === $job->id;
	}

	/**
	 * Move a queued job to running (sets started_at the first time).
	 *
	 * @param ProductDescriptor $d     Product.
	 * @param int               $jobId Job.
	 * @param string            $owner Lease owner.
	 * @return bool
	 */
	public static function promote( ProductDescriptor $d, int $jobId, string $owner ): bool {
		global $wpdb;
		$n = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = 'running', started_at = COALESCE(started_at, %s) WHERE id = %d AND status = 'queued' AND lock_owner = %s",
				Schema::table( $d, 'jobs' ),
				gmdate( 'Y-m-d H:i:s' ),
				$jobId,
				$owner
			)
		);
		return 1 === $n;
	}

	/**
	 * After promotion: is this job the first running job of its group? If not it goes back to the queue.
	 *
	 * @param ProductDescriptor $d     Product.
	 * @param Job               $job   Job (group).
	 * @param string            $owner Lease owner.
	 * @return bool True when this job keeps the group.
	 */
	public static function fence( ProductDescriptor $d, Job $job, string $owner ): bool {
		global $wpdb;
		if ( '' === $job->group ) {
			return true;
		}
		$table = Schema::table( $d, 'jobs' );
		$first = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE exclusive_group = %s AND status = 'running' ORDER BY queue_seq, id LIMIT 1", $table, $job->group ) );
		if ( (int) $first === $job->id ) {
			return true;
		}
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'queued', lock_owner = NULL, lock_expires = 0 WHERE id = %d AND status = 'running' AND lock_owner = %s", $table, $job->id, $owner ) );
		return false;
	}

	/**
	 * A job left the group (terminal state, pause, cancel): wake the next queue head.
	 *
	 * @param ProductDescriptor $d     Product.
	 * @param string            $group Group.
	 * @return void
	 */
	public static function kickGroup( ProductDescriptor $d, string $group ): void {
		global $wpdb;
		if ( '' === $group ) {
			return;
		}
		$head = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE exclusive_group = %s AND status = 'queued' ORDER BY queue_seq, id LIMIT 1", Schema::table( $d, 'jobs' ), $group ) );
		if ( null !== $head ) {
			Scheduler::enqueue( $d, (int) $head );
		}
	}
}
