<?php
/**
 * Job progress for the UI (AC-003-3, AC-003-11).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Jobs;

use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;
use Rotosix\CatalogRelay\Vendor\Core\Loader\Schema;

/**
 * Default fields: id, status, processed, failed, skipped, total (null when unknown), stalled, queue_pos.
 * "processed" counts every finished item (done + skipped + failed). A running job whose heartbeat is older than five minutes
 * is "stalled" (shown as "running (not responding)"); a successful takeover refreshes the heartbeat and clears it. A job
 * that has read everything and only waits for a retry is silent until that retry is due, so it counts as stalled only five
 * minutes after that.
 */
final class JobProgressService {

	const STALL_AFTER_S = 300;

	/**
	 * Progress of one job.
	 *
	 * @param ProductDescriptor $d  Product.
	 * @param int               $id Job id.
	 * @return array|null
	 */
	public static function get( ProductDescriptor $d, int $id ): ?array {
		global $wpdb;
		$table = Schema::table( $d, 'jobs' );
		// Signed: a heartbeat a moment newer than this statement's clock (second boundary, replica) must not make the
		// unsigned subtraction fail with "BIGINT UNSIGNED value is out of range".
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT *, (CAST(UNIX_TIMESTAMP() AS SIGNED) - CAST(heartbeat_at AS SIGNED)) AS idle_s FROM %i WHERE id = %d', $table, $id ), ARRAY_A );
		if ( ! $row ) {
			return null;
		}
		$job     = Job::fromRow( $row );
		$stalled = Job::RUNNING === $job->status && (int) $row['heartbeat_at'] > 0 && (int) $row['idle_s'] > self::STALL_AFTER_S;
		if ( $stalled && Cursor::exhausted( $job->cursorJson ) ) {
			$next    = JobStore::nextRetryAt( $d, $id ); // Only retries are left: the job is due again at the earliest one.
			$stalled = $next <= 0 || time() - $next > self::STALL_AFTER_S;
		}
		$position = 0;
		if ( Job::QUEUED === $job->status && '' !== $job->group ) {
			$ahead    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE exclusive_group = %s AND status = 'queued' AND (queue_seq < %d OR (queue_seq = %d AND id < %d))", $table, $job->group, (int) $row['queue_seq'], (int) $row['queue_seq'], $job->id ) );
			$position = $ahead + 1;
		}
		$progress = array(
			'id'        => $job->id,
			'status'    => $job->status,
			'processed' => $job->processed,
			'failed'    => $job->failed,
			'skipped'   => $job->skipped,
			'total'     => $job->total,
			'stalled'   => $stalled,
			'queue_pos' => $position,
		);
		$filtered = apply_filters( $d->prefix . 'core_job_progress', $progress, $job );
		return is_array( $filtered ) ? $filtered : $progress;
	}
}
