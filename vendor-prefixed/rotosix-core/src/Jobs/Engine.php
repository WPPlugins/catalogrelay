<?php
/**
 * Job engine (CORE-FR-003), instance form bound to a product.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Jobs;

use Rotosix\CatalogRelay\Vendor\Core\Exception\InvalidArgument;
use Rotosix\CatalogRelay\Vendor\Core\Exception\JobsUnavailable;
use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;
use Rotosix\CatalogRelay\Vendor\Core\Loader\Schema;
use Rotosix\CatalogRelay\Vendor\Core\Log\Logger;
use Rotosix\CatalogRelay\Vendor\Core\Testing\FaultInjector;
use Rotosix\CatalogRelay\Vendor\Core\Testing\SimulatedKill;

/**
 * Chunked execution with lease, fence, idempotent items, retry, memory and time budgets, control and exclusive groups.
 * Design sections 5.2, 5.3, 6.1, 6.2, 6.4. The static facade is JobEngine.
 *
 * A chunk runs as the user who created the job (see run()), and {prefix}core_job_chunk_end( int $jobId, string $state )
 * fires after every chunk that returned.
 *
 * Cleanup is deliberately explicit rather than in "finally" blocks: a killed process cleans nothing up, and tests must see
 * exactly that state. The only exception is the current user, which lives in memory only.
 */
final class Engine {

	/**
	 * Seconds before a job that left because of memory runs again: longer than an Action Scheduler queue request (30 s
	 * by default), so that request does not pick the job up again and a fresh process continues it.
	 */
	const MEMORY_RETRY_S = 60;

	/**
	 * Seconds before a job runs again after a database error left an item unsettled (the chunk is replayed then).
	 */
	const ERROR_RETRY_S = 60;

	/**
	 * User the chunk in progress runs as (null outside a chunk).
	 *
	 * @var int|null
	 */
	private static $runAs = null;

	/**
	 * Product.
	 *
	 * @var ProductDescriptor
	 */
	private $d;

	/**
	 * Constructor.
	 *
	 * @param ProductDescriptor $d Product.
	 */
	public function __construct( ProductDescriptor $d ) {
		$this->d = $d;
	}

	/**
	 * Create a job and schedule it (or advance it inline in an admin/CLI request).
	 *
	 * @param string $type   Job type id.
	 * @param array  $params Params.
	 * @param array  $opts   inline_s (int seconds); creator (int): the user the job runs as, given by a product whose job
	 *                       continues an earlier one (it keeps that job's user); default newJobCreator().
	 * @return int Job id.
	 * @throws JobsUnavailable When Action Scheduler cannot be used.
	 * @throws InvalidArgument For an unknown type.
	 */
	public function enqueue( string $type, array $params, array $opts = array() ): int {
		$status = Scheduler::status();
		if ( '' !== $status ) {
			throw new JobsUnavailable( $status );
		}
		$handler = JobRegistry::get( $this->d, $type );
		if ( ! $handler ) {
			throw new InvalidArgument( sprintf( 'Unknown job type "%s".', $type ) );
		}
		$creator = isset( $opts['creator'] ) ? max( 0, (int) $opts['creator'] ) : self::newJobCreator();
		$id      = JobStore::insert( $this->d, $type, $params, $handler->exclusiveGroup( $params ), $handler->cursorVersion(), $creator );
		$job     = JobStore::find( $this->d, $id );
		if ( $job ) {
			JobStore::announce( $this->d, $job, '', Job::QUEUED );
		}
		$inline = isset( $opts['inline_s'] ) ? (int) $opts['inline_s'] : 0;
		if ( $inline > 0 && self::inlineAllowed( $this->d ) ) {
			InlineDriver::advanceFor( $this->d, $id, $inline, 0 );
		} else {
			Scheduler::enqueue( $this->d, $id );
		}
		return $id;
	}

	/**
	 * Whether this request may advance jobs inline: admin (incl. admin-ajax/admin-post), WP-CLI or a REST request of a
	 * capable user; never the front end and never WP-Cron.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return bool
	 */
	public static function inlineAllowed( ProductDescriptor $d ): bool {
		if ( wp_doing_cron() ) {
			return false;
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return true;
		}
		if ( is_admin() ) {
			return true;
		}
		return defined( 'REST_REQUEST' ) && REST_REQUEST && current_user_can( $d->capability );
	}

	/**
	 * Creator of a new job, the user its chunks run as. A job created by a running chunk inherits that chunk's user; one
	 * created by WP-Cron or by Action Scheduler's queue runner belongs to nobody (user 0), because the user of such a
	 * request is incidental (the async runner carries the cookies of whoever's admin page dispatched it).
	 *
	 * @return int
	 */
	private static function newJobCreator(): int {
		if ( null !== self::$runAs ) {
			return self::$runAs;
		}
		if ( wp_doing_cron() || doing_action( 'action_scheduler_run_queue' ) ) {
			return 0;
		}
		return get_current_user_id();
	}

	/**
	 * The user a job runs as: its creator while that account exists, otherwise nobody (user 0). The creator's rights on
	 * this site apply: on multisite a user who is no member of the site has no role there, a super admin keeps every right.
	 *
	 * @param Job $job Job.
	 * @return int
	 */
	private static function runsAs( Job $job ): int {
		return $job->createdBy > 0 && false !== get_userdata( $job->createdBy ) ? $job->createdBy : 0;
	}

	/**
	 * Build a result record.
	 *
	 * @param string $state  ran|waiting|terminal|paused|cancelled|needs_manual|failed|denied|busy|lease_lost|memory|error|not_runnable.
	 * @param string $status Job status after the call.
	 * @return array
	 */
	private static function outcome( string $state, string $status ): array {
		return array(
			'state'  => $state,
			'status' => $status,
		);
	}

	/**
	 * Run one chunk of a job, as the user who created the job: what a chunk may do (for example store HTML unfiltered)
	 * must not depend on whose request happens to run it (an Action Scheduler runner, WP-Cron, an admin page, WP-CLI).
	 * The request's own user is back afterwards, also when the chunk throws.
	 *
	 * @param int   $jobId Job id.
	 * @param array $opts  schedule (bool, default true): reschedule through Action Scheduler afterwards.
	 * @return array {state:string, status:string}
	 */
	public function run( int $jobId, array $opts = array() ): array {
		$job = JobStore::find( $this->d, $jobId );
		if ( ! $job || ! in_array( $job->status, array( Job::QUEUED, Job::RUNNING ), true ) ) {
			return self::outcome( 'not_runnable', $job ? $job->status : 'missing' );
		}
		$user        = get_current_user_id();
		$outer       = self::$runAs;
		self::$runAs = self::runsAs( $job );
		wp_set_current_user( self::$runAs );
		try {
			$out = $this->runChunk( $job, $opts );
			do_action( $this->d->prefix . 'core_job_chunk_end', $jobId, $out['state'] );
			return $out;
		} finally {
			self::$runAs = $outer;
			wp_set_current_user( $user );
		}
	}

	/**
	 * Body of run().
	 *
	 * @param Job   $job  Job as run() read it (queued or running).
	 * @param array $opts Options of run().
	 * @return array {state:string, status:string}
	 */
	private function runChunk( Job $job, array $opts ): array {
		$d        = $this->d;
		$jobId    = $job->id;
		$schedule = ! isset( $opts['schedule'] ) || (bool) $opts['schedule'];
		$t0       = microtime( true );
		$type     = JobRegistry::get( $d, $job->type );
		if ( ! $type ) {
			Logger::log(
				Logger::ERROR,
				'job.unknown_type',
				array(
					'object_type' => 'job',
					'object_id'   => (string) $jobId,
					'context'     => array( 'type' => $job->type ),
				)
			); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
			if ( '' === $job->control ) {
				return self::outcome( 'not_runnable', $job->status );
			}
			// A pause or cancel asked for meanwhile still takes effect, so the job leaves its exclusive group (no finish()).
		}
		$owner = wp_generate_uuid4();
		$lease = Lease::acquire( $d, $jobId, $owner );
		if ( '' === $lease ) {
			return self::outcome( 'busy', $job->status ); // Another worker holds the lease: quiet exit (AC-003-2).
		}
		if ( 'takeover' === $lease ) {
			Logger::log(
				Logger::WARNING,
				'job.takeover',
				array(
					'object_type' => 'job',
					'object_id'   => (string) $jobId,
					'job_id'      => $jobId,
				)
			); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
		}
		$job = JobStore::find( $d, $jobId );
		if ( ! $job || ! in_array( $job->status, array( Job::QUEUED, Job::RUNNING ), true ) ) {
			Lease::release( $d, $jobId, $owner );
			return self::outcome( 'not_runnable', $job ? $job->status : 'missing' );
		}
		if ( '' !== $job->control ) {
			return $this->applyControl( $job, $type, $owner );
		}
		if ( ! $type ) {
			Lease::release( $d, $jobId, $owner );
			return self::outcome( 'not_runnable', $job->status );
		}
		if ( ! Admission::admit( $d, $job ) ) {
			Lease::release( $d, $jobId, $owner );
			return self::outcome( 'denied', $job->status );
		}
		if ( Job::QUEUED === $job->status ) {
			if ( ! Admission::promote( $d, $jobId, $owner ) ) {
				Lease::release( $d, $jobId, $owner );
				return self::outcome( 'denied', $job->status );
			}
			if ( ! Admission::fence( $d, $job, $owner ) ) {
				return self::outcome( 'denied', Job::QUEUED );
			}
			JobStore::announce( $d, $job, Job::QUEUED, Job::RUNNING );
			$job->status = Job::RUNNING;
		}

		$cursor = Cursor::decode( $job->cursorJson, $type );
		if ( ! $cursor['ok'] ) {
			return $this->needsManual( $job, $type, $owner, $cursor['reason'] );
		}
		$topts    = $type->options() + array(
			'budget_s'  => 8,
			'max_chunk' => 100,
		);
		$budget   = (float) apply_filters( $d->prefix . 'core_job_budget', (float) $topts['budget_s'], $job );
		$stats    = json_decode( (string) ( $job->row['stats_json'] ?? '' ), true );
		$avg_ms   = is_array( $stats ) ? (float) ( $stats['avg_item_ms'] ?? 0 ) : 0.0;
		$max_item = max( 1, (int) $topts['max_chunk'] );
		$max_item = $avg_ms > 0 ? (int) max( 1, min( $max_item, floor( 0.6 * $budget * 1000 / $avg_ms ) ) ) : $max_item;

		if ( $cursor['exhausted'] ) {
			$chunk = new Chunk( array(), null, true );
		} else {
			try {
				$chunk = $type->nextChunk( $job, $cursor['data'], $max_item );
			} catch ( SimulatedKill $kill ) {
				throw $kill;
			} catch ( \Throwable $e ) {
				return $this->fail( $job, $type, $owner, $e->getMessage() );
			}
		}

		$mem_limit = MemoryGuard::limit( $d, $job );
		$complete  = true;
		$error     = false;
		$ran_ms    = 0.0;
		$ran       = 0;
		$last      = count( $chunk->items ) - 1;
		$strikes   = array(
			'key'   => isset( $job->row['strike_key'] ) ? (string) $job->row['strike_key'] : '',
			'count' => (int) ( $job->row['strike_count'] ?? 0 ),
		);
		foreach ( $chunk->items as $i => $item ) {
			if ( MemoryGuard::exceeded( $mem_limit ) ) {
				if ( MemoryGuard::exitedBefore( $d ) ) {
					// This worker already left once because of memory and is still over the threshold: that is not the
					// next item's fault, so no strike; a fresh process continues the job.
					return $this->memoryExit( $job, $owner, $strikes, $schedule );
				}
				$strikes = array(
					'key'   => $item->key,
					'count' => $strikes['key'] === $item->key ? $strikes['count'] + 1 : 1,
				);
				if ( $strikes['count'] >= 3 ) {
					$forced = ItemRunner::forceFail( $d, $job, $item, 'memory', 'The item could not be started because memory stayed above the threshold three times in a row.' );
					if ( 'error' === $forced ) {
						$complete = false; // The item is not settled: keep the cursor, the chunk is replayed.
						$error    = true;
						break;
					}
					if ( 'failed' === $forced ) { // Not for an item of a replayed chunk that had already finished.
						Logger::log(
							Logger::ERROR,
							'job.item_memory_failed',
							array(
								'object_type' => 'job',
								'object_id'   => (string) $jobId,
								'job_id'      => $jobId,
								'context'     => array( 'item' => $item->key ),
							)
						); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
					}
					$strikes = array(
						'key'   => '',
						'count' => 0,
					);
					continue;
				}
				return $this->memoryExit( $job, $owner, $strikes, $schedule );
			}
			// Before every item, the first one too: nextChunk() may have outlived the lease (design 5.2).
			if ( ! Lease::renew( $d, $jobId, $owner ) ) {
				return self::outcome( 'lease_lost', Job::RUNNING );
			}
			$began  = microtime( true );
			$result = ItemRunner::run( $d, $job, $type, $item );
			if ( 'error' === $result ) {
				$complete = false; // A database error left the item unsettled: keep the cursor, the chunk is replayed.
				$error    = true;
				break;
			}
			if ( in_array( $result, array( 'done', 'skipped', 'failed', 'retry' ), true ) ) {
				$ran_ms += ( microtime( true ) - $began ) * 1000;
				++$ran;
			}
			if ( microtime( true ) - $t0 >= $budget ) {
				$complete = ( $i === $last ); // Stop between items only (AC-003-4).
				break;
			}
		}
		if ( $complete && microtime( true ) - $t0 < $budget ) {
			$retries = $this->runDueRetries( $job, $type, $owner, $max_item, $t0, $budget );
			if ( 'lease_lost' === $retries ) {
				return self::outcome( 'lease_lost', Job::RUNNING );
			}
			$error = 'error' === $retries;
		}

		FaultInjector::at( $d, 'before_cursor_commit', array( 'job' => $jobId ) );
		$counts = JobStore::counts( $d, $jobId );
		$values = array(
			'processed'    => $counts['done'] + $counts['skipped'] + $counts['failed'],
			'failed'       => $counts['failed'],
			'skipped'      => $counts['skipped'],
			'strike_count' => 0,
			'strike_key'   => null,
		);
		if ( $ran > 0 ) {
			$new_avg              = $avg_ms > 0 ? 0.7 * $avg_ms + 0.3 * ( $ran_ms / $ran ) : $ran_ms / $ran;
			$values['stats_json'] = (string) wp_json_encode( array( 'avg_item_ms' => round( $new_avg, 2 ) ) );
		}
		if ( null !== $chunk->total ) {
			$values['total'] = $chunk->total;
		}
		if ( $complete ) {
			$data                     = null !== $chunk->nextCursor ? $chunk->nextCursor : $cursor['data'];
			$values['cursor_json']    = Cursor::encode( $data, $type->cursorVersion(), $chunk->done );
			$values['cursor_version'] = $type->cursorVersion();
		}
		$fresh   = JobStore::find( $d, $jobId );
		$control = $fresh ? $fresh->control : '';
		$to      = Job::RUNNING;
		// Complete only without retries outstanding, an interrupted retry attempt included (runDueRetries() takes it up).
		if ( $complete && $chunk->done && 0 === $counts['retry_wait'] && ( 0 === $counts['started'] || 0 === JobStore::interruptedRetries( $d, $jobId ) ) ) {
			$to = $counts['failed'] > 0 ? Job::COMPLETED_WITH_FAILURE : Job::COMPLETED;
		} elseif ( 'cancel' === $control ) {
			$to = Job::CANCELLED;
		} elseif ( 'pause' === $control ) {
			$to = Job::PAUSED;
		}
		$values['status'] = $to;
		if ( Job::RUNNING !== $to ) {
			$values['control'] = '';
			if ( Job::PAUSED !== $to ) {
				$values['finished_at'] = gmdate( 'Y-m-d H:i:s' );
			}
		}
		$ok = JobStore::updateFenced( $d, $jobId, $owner, $values, array( 'heartbeat_at = UNIX_TIMESTAMP()', 'lock_owner = NULL', 'lock_expires = 0' ) );
		if ( ! $ok ) {
			return self::outcome( 'lease_lost', Job::RUNNING );
		}
		if ( Job::RUNNING !== $to ) {
			$this->concludeTransition( $job, $type, $to, $values );
			return self::outcome( Job::PAUSED === $to ? 'paused' : 'terminal', $to );
		}
		$waiting = $complete && $chunk->done; // Everything was read; only retries are outstanding.
		if ( $schedule ) {
			$next = $error ? time() + self::ERROR_RETRY_S : ( $waiting ? JobStore::nextRetryAt( $d, $jobId ) : 0 );
			if ( $next > time() ) {
				Scheduler::enqueueAt( $d, $jobId, $next );
			} else {
				Scheduler::enqueue( $d, $jobId );
			}
		}
		if ( $error ) {
			return self::outcome( 'error', Job::RUNNING );
		}
		return self::outcome( $waiting ? 'waiting' : 'ran', Job::RUNNING );
	}

	/**
	 * Announce a status change that ended or paused the job; terminal states call finish() once and wake the group.
	 *
	 * @param Job                   $job    Job as read before the chunk.
	 * @param JobTypeInterface|null $type   Type (null: not registered, finish() cannot run).
	 * @param string                $to     New status.
	 * @param array                 $values Values written, the item counters (processed, failed, skipped) among them.
	 * @return void
	 */
	private function concludeTransition( Job $job, ?JobTypeInterface $type, string $to, array $values ): void {
		JobStore::announce( $this->d, $job, Job::RUNNING, $to );
		if ( ! in_array( $to, Job::TERMINAL, true ) ) {
			Admission::kickGroup( $this->d, $job->group );
			return;
		}
		$this->finishJob(
			$job,
			$type,
			array(
				'status'    => $to,
				'processed' => (int) $values['processed'],
				'failed'    => (int) $values['failed'],
				'skipped'   => (int) $values['skipped'],
			)
		);
	}

	/**
	 * Call finish() of a job that reached a terminal state (when its type is registered), then wake its group.
	 *
	 * @param Job                   $job     Job.
	 * @param JobTypeInterface|null $type    Type.
	 * @param array                 $summary status, processed, failed, skipped (the total is read fresh).
	 * @return void
	 */
	private function finishJob( Job $job, ?JobTypeInterface $type, array $summary ): void {
		if ( $type ) {
			$fresh = JobStore::find( $this->d, $job->id );
			try {
				$type->finish(
					$fresh ? $fresh : $job,
					array(
						'status' => $summary['status'],
						'total'  => $fresh ? $fresh->total : $job->total,
					) + $summary
				);
			} catch ( SimulatedKill $kill ) {
				throw $kill;
			} catch ( \Throwable $e ) {
				Logger::log(
					Logger::ERROR,
					'job.finish_failed',
					array(
						'object_type' => 'job',
						'object_id'   => (string) $job->id,
						'job_id'      => $job->id,
						'context'     => array( 'error' => $e->getMessage() ),
					)
				); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
				self::noteFinishFailure( $this->d, $job->id, $e->getMessage() );
			}
		}
		Admission::kickGroup( $this->d, $job->group );
	}

	/**
	 * Show a failed finish() on the job (its status is already final): a product's own last step, such as sealing a
	 * preview, otherwise fails without a trace outside the log. An error the job already has is kept.
	 *
	 * @param ProductDescriptor $d       Product.
	 * @param int               $jobId   Job.
	 * @param string            $message Error.
	 * @return void
	 */
	private static function noteFinishFailure( ProductDescriptor $d, int $jobId, string $message ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET last_error = %s WHERE id = %d AND (last_error IS NULL OR last_error = '')", Schema::table( $d, 'jobs' ), mb_substr( $message, 0, 2000, 'UTF-8' ), $jobId ) );
	}

	/**
	 * Process retry-wait items that are due, and retry attempts a dead process left "started" (no chunk replay brings
	 * those back: ItemRunner's started branch reconciles them with their stored payload).
	 *
	 * @param Job              $job      Job.
	 * @param JobTypeInterface $type     Type.
	 * @param string           $owner    Lease owner.
	 * @param int              $limit    Maximum items.
	 * @param float            $t0       Chunk start.
	 * @param float            $budget   Budget in seconds.
	 * @return string '' or lease_lost|error.
	 */
	private function runDueRetries( Job $job, JobTypeInterface $type, string $owner, int $limit, float $t0, float $budget ): string {
		global $wpdb;
		$d    = $this->d;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT item_key, payload_json FROM %i WHERE job_id = %d AND ((status = 'retry_wait' AND next_retry_at <= %d) OR (status = 'started' AND payload_json IS NOT NULL)) ORDER BY next_retry_at, id LIMIT %d", Schema::table( $d, 'job_items' ), $job->id, time(), $limit ), ARRAY_A );
		foreach ( (array) $rows as $row ) {
			if ( ! Lease::renew( $d, $job->id, $owner ) ) {
				return 'lease_lost';
			}
			$payload = json_decode( (string) $row['payload_json'], true );
			$item    = new ItemRef( (string) $row['item_key'], is_array( $payload ) ? $payload : array() );
			$result  = is_array( $payload )
				? ItemRunner::run( $d, $job, $type, $item )
				: ItemRunner::forceFail( $d, $job, $item, 'payload_lost', 'The stored data of the item could not be read, so it was not retried.' ); // Never run the type without its data.
			if ( 'error' === $result ) {
				return 'error';
			}
			if ( microtime( true ) - $t0 >= $budget ) {
				break;
			}
		}
		return '';
	}

	/**
	 * Commit the strike counters and leave because of memory pressure; the chunk is replayed later, in another process.
	 *
	 * @param Job    $job      Job.
	 * @param string $owner    Lease owner.
	 * @param array  $strikes  key and count.
	 * @param bool   $schedule Reschedule.
	 * @return array
	 */
	private function memoryExit( Job $job, string $owner, array $strikes, bool $schedule ): array {
		$d = $this->d;
		MemoryGuard::noteExit( $d );
		$counts = JobStore::counts( $d, $job->id );
		$ok     = JobStore::updateFenced(
			$d,
			$job->id,
			$owner,
			array(
				'processed'    => $counts['done'] + $counts['skipped'] + $counts['failed'],
				'failed'       => $counts['failed'],
				'skipped'      => $counts['skipped'],
				'strike_key'   => $strikes['key'],
				'strike_count' => $strikes['count'],
			),
			array( 'heartbeat_at = UNIX_TIMESTAMP()', 'lock_owner = NULL', 'lock_expires = 0' )
		);
		if ( ! $ok ) {
			return self::outcome( 'lease_lost', Job::RUNNING );
		}
		Logger::log(
			Logger::WARNING,
			'job.memory_exit',
			array(
				'object_type' => 'job',
				'object_id'   => (string) $job->id,
				'job_id'      => $job->id,
				'context'     => array(
					'next_item' => $strikes['key'],
					'strike'    => $strikes['count'],
				),
			)
		); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
		if ( $schedule ) {
			Scheduler::enqueueAt( $d, $job->id, time() + self::MEMORY_RETRY_S );
		}
		return self::outcome( 'memory', Job::RUNNING );
	}

	/**
	 * Apply a pending pause/cancel at the block boundary before any work is done.
	 *
	 * @param Job                   $job   Job.
	 * @param JobTypeInterface|null $type  Type (null: not registered).
	 * @param string                $owner Lease owner.
	 * @return array
	 */
	private function applyControl( Job $job, ?JobTypeInterface $type, string $owner ): array {
		$to     = 'pause' === $job->control ? Job::PAUSED : Job::CANCELLED;
		$counts = JobStore::counts( $this->d, $job->id );
		// The counters are recounted: a worker that died before its commit left those of an earlier chunk in the row.
		$values = array(
			'status'    => $to,
			'control'   => '',
			'processed' => $counts['done'] + $counts['skipped'] + $counts['failed'],
			'failed'    => $counts['failed'],
			'skipped'   => $counts['skipped'],
		);
		if ( Job::CANCELLED === $to ) {
			$values['finished_at'] = gmdate( 'Y-m-d H:i:s' );
		}
		if ( ! JobStore::updateFenced( $this->d, $job->id, $owner, $values, array( 'lock_owner = NULL', 'lock_expires = 0' ) ) ) {
			return self::outcome( 'lease_lost', $job->status );
		}
		$this->concludeTransition( $job, $type, $to, $values );
		return self::outcome( Job::PAUSED === $to ? 'paused' : 'terminal', $to );
	}

	/**
	 * Cursor not understood: park the job, keep every byte of its data (AC-003-9).
	 *
	 * @param Job              $job    Job.
	 * @param JobTypeInterface $type   Type.
	 * @param string           $owner  Lease owner.
	 * @param string           $reason Reason.
	 * @return array
	 */
	private function needsManual( Job $job, JobTypeInterface $type, string $owner, string $reason ): array {
		unset( $type );
		$ok = JobStore::updateFenced(
			$this->d,
			$job->id,
			$owner,
			array(
				'status'     => Job::NEEDS_MANUAL,
				'last_error' => $reason,
			),
			array( 'lock_owner = NULL', 'lock_expires = 0' )
		); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
		if ( ! $ok ) {
			return self::outcome( 'lease_lost', $job->status ); // Nothing was written: the worker that owns the job now decides.
		}
		JobStore::announce( $this->d, $job, $job->status, Job::NEEDS_MANUAL, array( 'reason' => $reason ) );
		Admission::kickGroup( $this->d, $job->group );
		return self::outcome( 'needs_manual', Job::NEEDS_MANUAL );
	}

	/**
	 * Engine-level failure (for example nextChunk() threw): the job fails, finish() runs.
	 *
	 * @param Job              $job     Job.
	 * @param JobTypeInterface $type    Type.
	 * @param string           $owner   Lease owner.
	 * @param string           $message Error.
	 * @return array
	 */
	private function fail( Job $job, JobTypeInterface $type, string $owner, string $message ): array {
		$counts = JobStore::counts( $this->d, $job->id );
		$values = array(
			'status'      => Job::FAILED,
			'last_error'  => mb_substr( $message, 0, 2000, 'UTF-8' ), // Characters: wpdb refuses a query with a split character.
			'finished_at' => gmdate( 'Y-m-d H:i:s' ),
			'control'     => '',
			'processed'   => $counts['done'] + $counts['skipped'] + $counts['failed'],
			'failed'      => $counts['failed'],
			'skipped'     => $counts['skipped'],
		);
		if ( ! JobStore::updateFenced( $this->d, $job->id, $owner, $values, array( 'lock_owner = NULL', 'lock_expires = 0' ) ) ) {
			return self::outcome( 'lease_lost', Job::RUNNING ); // Not failed, so no announcement and no finish().
		}
		$this->concludeTransition( $job, $type, Job::FAILED, $values );
		return self::outcome( 'failed', Job::FAILED );
	}

	/**
	 * Ask for a pause (queued jobs pause at once, running jobs at the next block boundary).
	 *
	 * @param int $id Job.
	 * @return bool
	 */
	public function pause( int $id ): bool {
		return $this->requestControl( $id, 'pause' );
	}

	/**
	 * Ask for a cancel. Processed items are NOT rolled back (AC-003-8).
	 *
	 * @param int $id Job.
	 * @return bool
	 */
	public function cancel( int $id ): bool {
		return $this->requestControl( $id, 'cancel' );
	}

	/**
	 * Common implementation of pause/cancel. Asking a running job again for the pause or cancel it already has pending (a
	 * second click before the next block boundary) succeeds.
	 *
	 * @param int    $id      Job.
	 * @param string $control pause|cancel.
	 * @return bool
	 */
	private function requestControl( int $id, string $control ): bool {
		global $wpdb;
		$job = JobStore::find( $this->d, $id );
		if ( ! $job ) {
			return false;
		}
		// A job parked as needs_manual can be cancelled like a paused one: its cursor and items stay as they are.
		if ( Job::QUEUED === $job->status || ( in_array( $job->status, array( Job::PAUSED, Job::NEEDS_MANUAL ), true ) && 'cancel' === $control ) ) {
			$to     = 'pause' === $control ? Job::PAUSED : Job::CANCELLED;
			$values = array( 'control' => '' );
			if ( Job::CANCELLED === $to ) {
				$values['finished_at'] = gmdate( 'Y-m-d H:i:s' );
			}
			if ( ! JobStore::transition( $this->d, $job, $to, $values ) ) {
				return $this->requestControl( $id, $control );
			}
			if ( Job::CANCELLED === $to ) {
				$type = JobRegistry::get( $this->d, $job->type );
				$this->concludeCancelled( $job, $type );
			} else {
				Admission::kickGroup( $this->d, $job->group ); // The paused job left the group: wake the next head.
			}
			return true;
		}
		if ( Job::RUNNING === $job->status ) {
			// Applied at the next block boundary. A pause never replaces a pending cancel.
			$n = $wpdb->query( $wpdb->prepare( "UPDATE %i SET control = %s WHERE id = %d AND status = 'running' AND (%s = 'cancel' OR control <> 'cancel')", Schema::table( $this->d, 'jobs' ), $control, $id, $control ) );
			if ( 1 === $n ) {
				$this->logControl( $id, $control, Job::RUNNING );
				return true;
			}
			// Nothing changed (mysqli counts changed rows only): the same request again, a pending cancel, or the job moved on.
			$fresh = JobStore::find( $this->d, $id );
			if ( $fresh && Job::RUNNING === $fresh->status ) {
				return $control === $fresh->control;
			}
			return null !== $fresh && $this->requestControl( $id, $control );
		}
		return false;
	}

	/**
	 * finish() for a job cancelled while not running.
	 *
	 * @param Job                   $job  Job.
	 * @param JobTypeInterface|null $type Type.
	 * @return void
	 */
	private function concludeCancelled( Job $job, ?JobTypeInterface $type ): void {
		$this->finishJob(
			$job,
			$type,
			array(
				'status'    => Job::CANCELLED,
				'processed' => $job->processed,
				'failed'    => $job->failed,
				'skipped'   => $job->skipped,
			)
		);
	}

	/**
	 * Audit a control request that a worker applies later (or that only queues the job again): the status change it leads
	 * to is logged by the worker, under the job's own user, so the requester is recorded here.
	 *
	 * @param int    $id     Job.
	 * @param string $action pause|cancel|resume|recover.
	 * @param string $status Status of the job when asked.
	 * @return void
	 */
	private function logControl( int $id, string $action, string $status ): void {
		Logger::log(
			Logger::INFO,
			'job.control_requested',
			array(
				'object_type' => 'job',
				'object_id'   => (string) $id,
				'job_id'      => $id,
				'context'     => array(
					'action' => $action,
					'status' => $status,
				),
			)
		);
	}

	/**
	 * Resume a paused job from its cursor.
	 *
	 * @param int $id Job.
	 * @return bool
	 */
	public function resume( int $id ): bool {
		global $wpdb;
		$job = JobStore::find( $this->d, $id );
		if ( ! $job ) {
			return false;
		}
		if ( Job::RUNNING === $job->status && 'pause' === $job->control ) {
			// Withdraw the pending pause, never a cancel that replaced it meanwhile.
			if ( 1 === $wpdb->query( $wpdb->prepare( "UPDATE %i SET control = '' WHERE id = %d AND status = 'running' AND control = 'pause'", Schema::table( $this->d, 'jobs' ), $id ) ) ) {
				$this->logControl( $id, 'resume', Job::RUNNING );
				return true;
			}
			$fresh = JobStore::find( $this->d, $id );
			if ( $fresh && Job::RUNNING === $fresh->status ) {
				return '' === $fresh->control; // A concurrent resume withdrew it already.
			}
			return null !== $fresh && Job::PAUSED === $fresh->status && $this->resume( $id ); // The pause took effect meanwhile.
		}
		if ( Job::PAUSED !== $job->status ) {
			return false;
		}
		if ( ! JobStore::transition(
			$this->d,
			$job,
			Job::QUEUED,
			array(
				'control'   => '',
				'queue_seq' => JobStore::seq(),
			)
		) ) { // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
			return false;
		}
		Scheduler::enqueue( $this->d, $id );
		return true;
	}

	/**
	 * "Recover stuck job": re-enqueue a running job whose lease has expired (or any queued job).
	 *
	 * @param int $id Job.
	 * @return bool Whether an action was queued.
	 */
	public function recover( int $id ): bool {
		global $wpdb;
		$job = JobStore::find( $this->d, $id );
		if ( ! $job ) {
			return false;
		}
		if ( Job::QUEUED === $job->status ) {
			$ok = Scheduler::enqueue( $this->d, $id );
		} elseif ( Job::RUNNING === $job->status ) {
			$expired = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT lock_expires < UNIX_TIMESTAMP() FROM %i WHERE id = %d', Schema::table( $this->d, 'jobs' ), $id ) );
			$ok      = 1 === $expired && Scheduler::enqueue( $this->d, $id );
		} else {
			return false;
		}
		if ( $ok ) {
			$this->logControl( $id, 'recover', $job->status );
		}
		return $ok;
	}
}
