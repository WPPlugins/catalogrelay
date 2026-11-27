<?php
/**
 * jobs / job_items persistence helpers.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Jobs;

use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;
use Rotosix\CatalogRelay\Vendor\Core\Loader\Schema;
use Rotosix\CatalogRelay\Vendor\Core\Log\Logger;

/**
 * All SQL against the jobs tables that more than one class needs.
 */
final class JobStore {

	/**
	 * Load a job.
	 *
	 * @param ProductDescriptor $d  Product.
	 * @param int               $id Job id.
	 * @return Job|null
	 */
	public static function find( ProductDescriptor $d, int $id ): ?Job {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Schema::table( $d, 'jobs' ), $id ), ARRAY_A );
		return $row ? Job::fromRow( $row ) : null;
	}

	/**
	 * Microsecond timestamp used as queue_seq.
	 *
	 * @return int
	 */
	public static function seq(): int {
		return (int) floor( microtime( true ) * 1000000 );
	}

	/**
	 * Insert a queued job.
	 *
	 * @param ProductDescriptor $d       Product.
	 * @param string            $type    Type id.
	 * @param array             $params  Params.
	 * @param string            $group   Exclusive group.
	 * @param int               $version Cursor version of the type.
	 * @param int|null          $creator User the job runs as (null: the current user).
	 * @return int Job id.
	 * @throws \RuntimeException When the insert fails.
	 */
	public static function insert( ProductDescriptor $d, string $type, array $params, string $group, int $version, ?int $creator = null ): int {
		global $wpdb;
		if ( null === $creator ) {
			$creator = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0;
		}
		$ok = $wpdb->insert(
			Schema::table( $d, 'jobs' ),
			array(
				'job_type'        => $type,
				'status'          => Job::QUEUED,
				'exclusive_group' => $group,
				'queue_seq'       => self::seq(),
				'params_json'     => wp_json_encode( $params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
				'cursor_version'  => $version,
				'created_by'      => $creator,
				'created_at'      => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%s', '%s', '%s', '%d', '%s', '%d', '%d', '%s' )
		);
		if ( ! $ok ) {
			throw new \RuntimeException( 'Could not create the job: ' . $wpdb->last_error );
		}
		return (int) $wpdb->insert_id;
	}

	/**
	 * Per-status item counters of a job.
	 *
	 * @param ProductDescriptor $d     Product.
	 * @param int               $jobId Job.
	 * @return array status => count (done, skipped, failed, retry_wait, started).
	 */
	public static function counts( ProductDescriptor $d, int $jobId ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS n FROM %i WHERE job_id = %d GROUP BY status', Schema::table( $d, 'job_items' ), $jobId ), ARRAY_A );
		$out  = array(
			'done'       => 0,
			'skipped'    => 0,
			'failed'     => 0,
			'retry_wait' => 0,
			'started'    => 0,
		);
		foreach ( (array) $rows as $row ) {
			$out[ $row['status'] ] = (int) $row['n'];
		}
		return $out;
	}

	/**
	 * Earliest retry time among waiting items and interrupted retry attempts (0 when none).
	 *
	 * @param ProductDescriptor $d     Product.
	 * @param int               $jobId Job.
	 * @return int
	 */
	public static function nextRetryAt( ProductDescriptor $d, int $jobId ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT MIN(next_retry_at) FROM %i WHERE job_id = %d AND (status = 'retry_wait' OR (status = 'started' AND payload_json IS NOT NULL))", Schema::table( $d, 'job_items' ), $jobId ) );
	}

	/**
	 * Retry attempts whose process died after it marked them "started": only a retry keeps its payload in a started row,
	 * and no chunk replay brings such an item back (its chunk was committed long ago), so the engine looks for them.
	 *
	 * @param ProductDescriptor $d     Product.
	 * @param int               $jobId Job.
	 * @return int
	 */
	public static function interruptedRetries( ProductDescriptor $d, int $jobId ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE job_id = %d AND status = 'started' AND payload_json IS NOT NULL", Schema::table( $d, 'job_items' ), $jobId ) );
	}

	/**
	 * UPDATE guarded by the lease owner ("fence"). Column names are internal constants, values go through prepare().
	 *
	 * @param ProductDescriptor $d      Product.
	 * @param int               $jobId  Job.
	 * @param string            $owner  Lease owner.
	 * @param array             $values Column => value (null becomes NULL; ints %d; everything else %s).
	 * @param string[]          $raw    Extra literal SQL assignments such as "heartbeat_at = UNIX_TIMESTAMP()".
	 * @return bool False when the lease was lost (no row matched).
	 */
	public static function updateFenced( ProductDescriptor $d, int $jobId, string $owner, array $values, array $raw = array() ): bool {
		global $wpdb;
		$sets = $raw;
		$args = array( Schema::table( $d, 'jobs' ) );
		foreach ( $values as $col => $value ) {
			if ( null === $value ) {
				$sets[] = $col . ' = NULL';
			} else {
				$sets[] = $col . ( is_int( $value ) ? ' = %d' : ' = %s' );
				$args[] = $value;
			}
		}
		$args[] = $jobId;
		$args[] = $owner;
		$sql    = 'UPDATE %i SET ' . implode( ', ', $sets ) . ' WHERE id = %d AND lock_owner = %s';
		$n      = $wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- column names are internal constants.
		return 1 === $n;
	}

	/**
	 * Fire the status hook and write the audit event.
	 *
	 * @param ProductDescriptor $d    Product.
	 * @param Job               $job  Job (type, id, group).
	 * @param string            $prev Previous status.
	 * @param string            $to   New status.
	 * @param array             $ctx  Extra log context.
	 * @return void
	 */
	public static function announce( ProductDescriptor $d, Job $job, string $prev, string $to, array $ctx = array() ): void {
		$level = in_array( $to, array( Job::FAILED, Job::NEEDS_MANUAL ), true ) ? Logger::ERROR : Logger::INFO;
		Logger::log(
			$level,
			'job.' . $to,
			array(
				'object_type' => 'job',
				'object_id'   => (string) $job->id,
				'job_id'      => $job->id,
				'context'     => array_merge(
					array(
						'type' => $job->type,
						'prev' => $prev,
					),
					$ctx
				),
			)
		);
		do_action( $d->prefix . 'core_job_status_changed', $job->id, $to, $job->type, $prev );
	}

	/**
	 * Plain status change without a lease (control actions): conditional on the current status.
	 *
	 * @param ProductDescriptor $d      Product.
	 * @param Job               $job    Job as last read.
	 * @param string            $to     New status.
	 * @param array             $values Extra columns.
	 * @return bool
	 */
	public static function transition( ProductDescriptor $d, Job $job, string $to, array $values = array() ): bool {
		global $wpdb;
		$values['status'] = $to;
		$n                = $wpdb->update(
			Schema::table( $d, 'jobs' ),
			$values,
			array(
				'id'     => $job->id,
				'status' => $job->status,
			)
		); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
		if ( 1 !== $n ) {
			return false;
		}
		self::announce( $d, $job, $job->status, $to );
		return true;
	}
}
