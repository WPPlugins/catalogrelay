<?php
/**
 * Per-item idempotency (design 6.2).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Jobs;

use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;
use Rotosix\CatalogRelay\Vendor\Core\Loader\Schema;
use Rotosix\CatalogRelay\Vendor\Core\Log\Logger;
use Rotosix\CatalogRelay\Vendor\Core\Testing\FaultInjector;
use Rotosix\CatalogRelay\Vendor\Core\Testing\SimulatedKill;

/**
 * Wraps processItem() with the completion marker in job_items. The library cannot make "business write + marker"
 * atomic; the gap is closed by JobTypeInterface::reconcile() for items found in the "started" state.
 *
 * An item the engine fails on its own (interrupted repeatedly, undecidable after an interruption, retries used up, retry
 * data too large or unreadable, memory) is announced with the action
 * {prefix}core_job_item_failed( int $jobId, string $jobType, string $itemKey, array $payload, string $code, string $message ),
 * because the type never sees these outcomes otherwise.
 */
final class ItemRunner {

	const POISON_LIMIT = 3;

	/**
	 * Largest retry payload in bytes: payload_json is a TEXT column, a longer value would be cut and the retry would run
	 * without the item's data.
	 */
	const PAYLOAD_MAX = 65535;

	/**
	 * Run (or skip) one item.
	 *
	 * @param ProductDescriptor $d    Product.
	 * @param Job               $job  Job.
	 * @param JobTypeInterface  $type Type.
	 * @param ItemRef           $item Item.
	 * @return string noop|wait|done|skipped|failed|retry|error (error: a database statement failed, the item is not settled).
	 */
	public static function run( ProductDescriptor $d, Job $job, JobTypeInterface $type, ItemRef $item ): string {
		global $wpdb;
		$table   = Schema::table( $d, 'job_items' );
		$now     = gmdate( 'Y-m-d H:i:s' );
		$row     = $wpdb->get_row( $wpdb->prepare( 'SELECT status, crash_count, attempt, next_retry_at FROM %i WHERE job_id = %d AND item_key = %s', $table, $job->id, $item->key ), ARRAY_A );
		$attempt = 1;
		if ( $row ) {
			$attempt = max( 1, (int) $row['attempt'] );
			switch ( $row['status'] ) {
				case 'done':
				case 'skipped':
				case 'failed':
					return 'noop';
				case 'retry_wait':
					if ( (int) $row['next_retry_at'] > time() ) {
						return 'wait';
					}
					$n = $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'started', updated_at = %s WHERE job_id = %d AND item_key = %s AND status = 'retry_wait'", $table, $now, $job->id, $item->key ) );
					if ( false === $n ) {
						return self::dbError( $job, $item );
					}
					if ( 1 !== $n ) {
						return 'noop'; // Another runner started this attempt meanwhile.
					}
					break;
				case 'started':
					if ( false === $wpdb->query( $wpdb->prepare( 'UPDATE %i SET crash_count = crash_count + 1, updated_at = %s WHERE job_id = %d AND item_key = %s', $table, $now, $job->id, $item->key ) ) ) {
						return self::dbError( $job, $item );
					}
					if ( (int) $row['crash_count'] + 1 >= self::POISON_LIMIT ) {
						return self::engineFail( $d, $job, $item, 'crashed_repeatedly', 'The item was interrupted repeatedly and was given up.' );
					}
					$verdict = self::reconcile( $type, $job, $item );
					if ( ReconcileResult::APPLIED === $verdict ) {
						return false === self::mark( $d, $job, $item, 'done', null, null, null ) ? self::dbError( $job, $item ) : 'done';
					}
					if ( ReconcileResult::INDETERMINATE === $verdict ) {
						return self::engineFail( $d, $job, $item, 'needs_review', 'It could not be determined whether the item was applied.' );
					}
					break;
			}
		} else {
			$n = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (job_id, item_key, status, attempt, updated_at) VALUES (%d, %s, 'started', 1, %s)", $table, $job->id, $item->key, $now ) );
			if ( false === $n ) {
				return self::dbError( $job, $item ); // Not a lost race: the item has no row, so nothing would ever find it again.
			}
			if ( 1 !== $n ) {
				return 'noop'; // Somebody else claimed the item.
			}
		}
		FaultInjector::at(
			$d,
			'after_started',
			array(
				'job'  => $job->id,
				'item' => $item->key,
			)
		); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
		try {
			$result = $type->processItem( $job, $item );
		} catch ( SimulatedKill $kill ) {
			throw $kill;
		} catch ( \Throwable $e ) {
			$result = ItemResult::retry( 'exception', $e->getMessage() );
		}
		if ( ! $result instanceof ItemResult ) { // @phpstan-ignore instanceof.alwaysTrue
			$result = ItemResult::failed( 'bad_result', 'processItem() must return an ItemResult.' );
		}
		FaultInjector::at(
			$d,
			'after_process',
			array(
				'job'  => $job->id,
				'item' => $item->key,
			)
		); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
		$outcome = self::finishItem( $d, $job, $type, $item, $result, $attempt );
		FaultInjector::at(
			$d,
			'after_done',
			array(
				'job'  => $job->id,
				'item' => $item->key,
			)
		); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
		return $outcome;
	}

	/**
	 * Ask the type, treating a throwing reconcile() as indeterminate.
	 *
	 * @param JobTypeInterface $type Type.
	 * @param Job              $job  Job.
	 * @param ItemRef          $item Item.
	 * @return int
	 */
	private static function reconcile( JobTypeInterface $type, Job $job, ItemRef $item ): int {
		try {
			return $type->reconcile( $job, $item );
		} catch ( SimulatedKill $kill ) {
			throw $kill;
		} catch ( \Throwable $e ) {
			return ReconcileResult::INDETERMINATE;
		}
	}

	/**
	 * Persist the outcome of processItem().
	 *
	 * @param ProductDescriptor $d       Product.
	 * @param Job               $job     Job.
	 * @param JobTypeInterface  $type    Type.
	 * @param ItemRef           $item    Item.
	 * @param ItemResult        $result  Result.
	 * @param int               $attempt Current attempt number (1 = first try).
	 * @return string
	 */
	private static function finishItem( ProductDescriptor $d, Job $job, JobTypeInterface $type, ItemRef $item, ItemResult $result, int $attempt ): string {
		global $wpdb;
		switch ( $result->status ) {
			case ItemResult::DONE:
				return false === self::mark( $d, $job, $item, 'done', $result->resultRef, null, null ) ? self::dbError( $job, $item ) : 'done';
			case ItemResult::SKIPPED:
				return false === self::mark( $d, $job, $item, 'skipped', $result->resultRef, $result->errorCode, $result->errorMsg ) ? self::dbError( $job, $item ) : 'skipped';
			case ItemResult::RETRY:
				$opts    = $type->options();
				$max     = isset( $opts['max_retries'] ) ? (int) $opts['max_retries'] : 3;
				$backoff = ! empty( $opts['backoff_s'] ) ? array_values( (array) $opts['backoff_s'] ) : array( 60, 300, 900 );
				if ( $attempt > $max ) {
					return self::engineFail( $d, $job, $item, (string) $result->errorCode, (string) $result->errorMsg );
				}
				$payload = (string) wp_json_encode( $item->payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); // '' = not encodable.
				if ( '' === $payload || strlen( $payload ) > self::PAYLOAD_MAX ) {
					Logger::log(
						Logger::WARNING,
						'job.item_retry_impossible',
						array(
							'object_type' => 'job',
							'object_id'   => (string) $job->id,
							'job_id'      => $job->id,
							'context'     => array(
								'item'  => $item->key,
								'bytes' => strlen( $payload ),
							),
						)
					); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
					return self::engineFail( $d, $job, $item, (string) $result->errorCode, (string) $result->errorMsg );
				}
				$wait = (int) $backoff[ min( $attempt - 1, count( $backoff ) - 1 ) ];
				$n    = $wpdb->query(
					$wpdb->prepare(
						"UPDATE %i SET status = 'retry_wait', attempt = %d, next_retry_at = %d, payload_json = %s, error_code = %s, error_msg = %s, updated_at = %s WHERE job_id = %d AND item_key = %s AND status = 'started'",
						Schema::table( $d, 'job_items' ),
						$attempt + 1,
						time() + $wait,
						$payload,
						(string) $result->errorCode,
						(string) $result->errorMsg,
						gmdate( 'Y-m-d H:i:s' ),
						$job->id,
						$item->key
					)
				);
				return false === $n ? self::dbError( $job, $item ) : 'retry';
			default:
				return false === self::mark( $d, $job, $item, 'failed', $result->resultRef, $result->errorCode, $result->errorMsg ) ? self::dbError( $job, $item ) : 'failed';
		}
	}

	/**
	 * Final marker for an item (only moves rows that are still "started").
	 *
	 * @param ProductDescriptor $d      Product.
	 * @param Job               $job    Job.
	 * @param ItemRef           $item   Item.
	 * @param string            $status done|skipped|failed.
	 * @param string|null       $ref    Receipt.
	 * @param string|null       $code   Error code.
	 * @param string|null       $msg    Error message.
	 * @return int|bool Rows changed (0 when the item was settled meanwhile), false on a database error.
	 */
	private static function mark( ProductDescriptor $d, Job $job, ItemRef $item, string $status, ?string $ref, ?string $code, ?string $msg ) {
		global $wpdb;
		return $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = %s, payload_json = NULL, result_ref = NULLIF(%s, ''), error_code = NULLIF(%s, ''), error_msg = NULLIF(%s, ''), updated_at = %s WHERE job_id = %d AND item_key = %s AND status = 'started'",
				Schema::table( $d, 'job_items' ),
				$status,
				$ref,
				$code,
				$msg,
				gmdate( 'Y-m-d H:i:s' ),
				$job->id,
				$item->key
			)
		);
	}

	/**
	 * Fail a started item on the engine's own decision and announce it.
	 *
	 * @param ProductDescriptor $d    Product.
	 * @param Job               $job  Job.
	 * @param ItemRef           $item Item.
	 * @param string            $code Error code.
	 * @param string            $msg  Message.
	 * @return string failed|error
	 */
	private static function engineFail( ProductDescriptor $d, Job $job, ItemRef $item, string $code, string $msg ): string {
		$n = self::mark( $d, $job, $item, 'failed', null, $code, $msg );
		if ( false === $n ) {
			return self::dbError( $job, $item );
		}
		if ( 1 === $n ) {
			self::announceFailure( $d, $job, $item, $code, $msg );
		}
		return 'failed';
	}

	/**
	 * The action for an item the engine failed on its own.
	 *
	 * @param ProductDescriptor $d    Product.
	 * @param Job               $job  Job.
	 * @param ItemRef           $item Item (with the payload the type built for it, or the stored retry payload).
	 * @param string            $code Error code.
	 * @param string            $msg  Message.
	 * @return void
	 */
	private static function announceFailure( ProductDescriptor $d, Job $job, ItemRef $item, string $code, string $msg ): void {
		do_action( $d->prefix . 'core_job_item_failed', $job->id, $job->type, $item->key, $item->payload, $code, $msg );
	}

	/**
	 * A statement on the item's row failed (deadlock, lock wait timeout, lost connection, refused query): the item is not
	 * settled and the engine must not move past it.
	 *
	 * @param Job     $job  Job.
	 * @param ItemRef $item Item.
	 * @return string "error".
	 */
	private static function dbError( Job $job, ItemRef $item ): string {
		global $wpdb;
		Logger::log(
			Logger::ERROR,
			'job.item_db_error',
			array(
				'object_type' => 'job',
				'object_id'   => (string) $job->id,
				'job_id'      => $job->id,
				'context'     => array(
					'item'  => $item->key,
					'error' => (string) $wpdb->last_error,
				),
			)
		); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
		return 'error';
	}

	/**
	 * Mark an item failed without running it (memory strikes, unreadable retry data).
	 *
	 * @param ProductDescriptor $d    Product.
	 * @param Job               $job  Job.
	 * @param ItemRef           $item Item.
	 * @param string            $code Error code.
	 * @param string            $msg  Message.
	 * @return string failed (failed now), noop (it had already finished) or error (database error).
	 */
	public static function forceFail( ProductDescriptor $d, Job $job, ItemRef $item, string $code, string $msg ): string {
		global $wpdb;
		$table = Schema::table( $d, 'job_items' );
		$now   = gmdate( 'Y-m-d H:i:s' );
		if ( false === $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (job_id, item_key, status, attempt, updated_at) VALUES (%d, %s, 'started', 1, %s)", $table, $job->id, $item->key, $now ) ) ) {
			return self::dbError( $job, $item );
		}
		$n = $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'failed', payload_json = NULL, error_code = %s, error_msg = %s, updated_at = %s WHERE job_id = %d AND item_key = %s AND status IN ('started', 'retry_wait')", $table, $code, $msg, $now, $job->id, $item->key ) );
		if ( false === $n ) {
			return self::dbError( $job, $item );
		}
		if ( 1 !== $n ) {
			return 'noop';
		}
		self::announceFailure( $d, $job, $item, $code, $msg );
		return 'failed';
	}
}
