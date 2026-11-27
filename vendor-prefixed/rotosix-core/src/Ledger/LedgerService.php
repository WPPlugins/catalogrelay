<?php
/**
 * Snapshot ledger (CORE-FR-005), instance form bound to a product.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Ledger;

use Rotosix\CatalogRelay\Vendor\Core\Exception\BatchBusy;
use Rotosix\CatalogRelay\Vendor\Core\Exception\BatchNotRollbackable;
use Rotosix\CatalogRelay\Vendor\Core\Exception\InvalidArgument;
use Rotosix\CatalogRelay\Vendor\Core\Exception\RestoreFailed;
use Rotosix\CatalogRelay\Vendor\Core\Exception\RollbackRejected;
use Rotosix\CatalogRelay\Vendor\Core\Exception\SnapshotFailed;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\Engine;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\InlineDriver;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\Job;
use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;
use Rotosix\CatalogRelay\Vendor\Core\Loader\Schema;
use Rotosix\CatalogRelay\Vendor\Core\Log\LogMaintenance;
use Rotosix\CatalogRelay\Vendor\Core\Log\Logger;
use Rotosix\CatalogRelay\Vendor\Core\Log\Redactor;
use Rotosix\CatalogRelay\Vendor\Core\Plan\DryRunGuard;
use Rotosix\CatalogRelay\Vendor\Core\Testing\FaultInjector;

/**
 * Batches, write-ahead snapshots, rollback, expiry, quarantine and read-only queries. The static facade is Ledger.
 */
final class LedgerService {

	const KEEP_STATES   = array( 'rolled_back', 'gone', 'forced' );
	const RETRY_STATES  = array( 'written', 'captured', 'conflict', 'restore_failed' );
	const DELETE_BATCH  = 1000;
	const DELETE_BUDGET = 8.0;

	/**
	 * Rows whose object may be parked (also those a crash left mid-move or mid-release): the only pointer to it, so
	 * never deleted with an expired batch.
	 */
	const PARKED_STATES = array( 'quarantined', 'quarantining', 'releasing' );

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
	 * Table name.
	 *
	 * @param string $suffix ledger|ledger_batches.
	 * @return string
	 */
	private function t( string $suffix ): string {
		return Schema::table( $this->d, $suffix );
	}

	/**
	 * UTC datetime from an option value.
	 *
	 * @param mixed $value Unix time or "Y-m-d H:i:s".
	 * @return string
	 * @throws InvalidArgument When it cannot be parsed.
	 */
	private static function datetime( $value ): string {
		if ( is_int( $value ) ) {
			return gmdate( 'Y-m-d H:i:s', $value );
		}
		$ts = strtotime( (string) $value . ' UTC' );
		if ( false === $ts ) {
			throw new InvalidArgument( 'expires_at must be a UTC datetime, a Unix time or null.' );
		}
		return gmdate( 'Y-m-d H:i:s', $ts );
	}

	/**
	 * Open a batch.
	 *
	 * @param string $type Batch type.
	 * @param array  $opts label, rollbackable (false without snapshots), snapshots, expires_at (absent = default, null = never), plan_id, job_id, summary, created_by.
	 * @return Batch
	 * @throws \Rotosix\CatalogRelay\Vendor\Core\Exception\SnapshotQuotaExceeded When the snapshot quota is full.
	 */
	public function beginBatch( string $type, array $opts = array() ): Batch {
		global $wpdb;
		$rollbackable = ! array_key_exists( 'rollbackable', $opts ) || (bool) $opts['rollbackable'];
		$snapshots    = array_key_exists( 'snapshots', $opts ) ? (bool) $opts['snapshots'] : $rollbackable;
		$rollbackable = $rollbackable && $snapshots; // Without snapshots there is nothing to roll back (AC-005-8).
		if ( $snapshots ) {
			Quota::check( $this->d );
		}
		if ( array_key_exists( 'expires_at', $opts ) ) {
			$expires = null === $opts['expires_at'] ? null : self::datetime( $opts['expires_at'] );
		} else {
			$days    = max( 1, min( 90, (int) $this->d->ledgerRetentionDays ) );
			$expires = gmdate( 'Y-m-d H:i:s', time() + $days * DAY_IN_SECONDS );
		}
		$row = array(
			'batch_type'   => mb_substr( $type, 0, 64, 'UTF-8' ), // Characters: a byte cut could split one, and wpdb refuses invalid UTF-8.
			'label'        => mb_substr( (string) ( $opts['label'] ?? '' ), 0, 190, 'UTF-8' ),
			'status'       => 'open',
			'rollbackable' => $rollbackable ? 1 : 0,
			'snapshots'    => $snapshots ? 1 : 0,
			'plan_id'      => isset( $opts['plan_id'] ) ? (int) $opts['plan_id'] : null,
			'job_id'       => isset( $opts['job_id'] ) ? (int) $opts['job_id'] : null,
			'summary_json' => isset( $opts['summary'] ) ? (string) wp_json_encode( $opts['summary'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : null,
			'created_by'   => isset( $opts['created_by'] ) ? (int) $opts['created_by'] : get_current_user_id(),
			'created_at'   => gmdate( 'Y-m-d H:i:s' ),
			'expires_at'   => $expires,
		);
		$ok  = $wpdb->insert( $this->t( 'ledger_batches' ), $row );
		if ( ! $ok ) {
			throw new \RuntimeException( 'Could not open the ledger batch: ' . $wpdb->last_error );
		}
		$id = (int) $wpdb->insert_id;
		if ( ! $snapshots ) {
			Logger::log(
				Logger::WARNING,
				'ledger.no_rollback_point',
				array(
					'object_type' => 'ledger_batch',
					'object_id'   => (string) $id,
					'context'     => array( 'type' => $type ),
				)
			); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
		}
		$batch = $this->batch( $id );
		$this->announce( $id, 'open', $type, '' );
		return $batch;
	}

	/**
	 * Load a batch.
	 *
	 * @param int $id Batch id.
	 * @return Batch|null
	 */
	public function batch( int $id ): ?Batch {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->t( 'ledger_batches' ), $id ), ARRAY_A );
		return $row ? Batch::fromRow( $row ) : null;
	}

	/**
	 * Hook and log for a batch status change.
	 *
	 * @param int    $id   Batch.
	 * @param string $to   New status.
	 * @param string $type Batch type.
	 * @param string $prev Previous status.
	 * @param array  $ctx  Extra log context.
	 * @return void
	 */
	private function announce( int $id, string $to, string $type, string $prev, array $ctx = array() ): void {
		Logger::log(
			Logger::INFO,
			'ledger.' . $to,
			array(
				'object_type' => 'ledger_batch',
				'object_id'   => (string) $id,
				'context'     => array_merge(
					array(
						'type' => $type,
						'prev' => $prev,
					),
					$ctx
				),
			)
		); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
		do_action( $this->d->prefix . 'core_ledger_status_changed', $id, $to, $type, $prev );
	}

	/**
	 * Mark an open batch as committed (all writes issued).
	 *
	 * @param int $id Batch.
	 * @return bool
	 */
	public function commitBatch( int $id ): bool {
		return $this->setBatchStatus( $id, array( 'open' ), 'committed' );
	}

	/**
	 * Conditional batch status change.
	 *
	 * @param int      $id     Batch.
	 * @param string[] $from   Allowed statuses.
	 * @param string   $to     New status.
	 * @param array    $values Extra columns.
	 * @return bool
	 */
	public function setBatchStatus( int $id, array $from, string $to, array $values = array() ): bool {
		global $wpdb;
		$batch = $this->batch( $id );
		if ( ! $batch || ! in_array( $batch->status, $from, true ) ) {
			return false;
		}
		$values['status'] = $to;
		$n                = $wpdb->update(
			$this->t( 'ledger_batches' ),
			$values,
			array(
				'id'     => $id,
				'status' => $batch->status,
			)
		); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
		if ( 1 !== $n ) {
			return false;
		}
		$this->announce( $id, $to, $batch->type, $batch->status );
		return true;
	}

	/**
	 * Snapshot an object, then run the write (design 5.5).
	 *
	 * @param Batch    $b         Batch.
	 * @param string   $adapterId Adapter id.
	 * @param string   $ref       Object reference.
	 * @param callable $write     The write.
	 * @param array    $opts      email: personal data subject (stored as a hash only, for privacy erasure).
	 * @return void
	 * @throws SnapshotFailed When the snapshot could not be stored; $write is not run.
	 * @throws BatchBusy When the batch no longer takes writes (rolling back, rolled back, expired) or the object's ledger
	 *                   row is already being or has been rolled back; $write is not run.
	 * @throws InvalidArgument For an unknown adapter, a reference that is empty or longer than 128 characters, or one that
	 *                         differs from another object's reference in the batch only by case, accents or trailing spaces.
	 */
	public function guardedWrite( Batch $b, string $adapterId, string $ref, callable $write, array $opts = array() ): void {
		global $wpdb;
		DryRunGuard::assertWritable( 'Ledger::guardedWrite' );
		if ( ! $b->snapshots ) {
			call_user_func( $write ); // "Continue without a rollback point" (AC-005-8): nothing is recorded.
			return;
		}
		if ( '' === $ref || mb_strlen( $ref ) > 128 ) {
			throw new InvalidArgument( 'A ledger object reference must be 1-128 characters.' ); // object_ref is varchar(128): a longer one would be cut.
		}
		$adapter = AdapterRegistry::get( $this->d, $adapterId );
		if ( ! $adapter ) {
			throw new InvalidArgument( sprintf( 'Unknown snapshot adapter "%s".', $adapterId ) );
		}
		// $b was read earlier: a write into a batch that is (being) rolled back or past its retention would have no rollback
		// point, and the bytes of its snapshot would never be released.
		$now = $this->batch( $b->id );
		if ( ! $now || ! in_array( $now->status, array( 'open', 'committed' ), true ) || $now->isExpired() ) {
			throw new BatchBusy( sprintf( 'Ledger batch %d takes no more writes (status %s).', $b->id, $now ? $now->status : 'missing' ) );
		}
		$table   = $this->t( 'ledger' );
		$subject = ! empty( $opts['email'] ) ? Redactor::subjectHash( (string) $opts['email'] ) : null;
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (batch_id, adapter, object_ref, state, subject_hash, updated_at) VALUES (%d, %s, %s, 'write_failed', NULLIF(%s, ''), %s) ON DUPLICATE KEY UPDATE id = id",
				$table,
				$b->id,
				$adapterId,
				$ref,
				(string) $subject,
				gmdate( 'Y-m-d H:i:s' )
			)
		);
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, state, snap_bytes, object_ref FROM %i WHERE batch_id = %d AND adapter = %s AND object_ref = %s', $table, $b->id, $adapterId, $ref ), ARRAY_A );
		if ( ! $row ) {
			throw new SnapshotFailed( 'The ledger row could not be created: ' . $wpdb->last_error );
		}
		if ( (string) $row['object_ref'] !== $ref ) {
			// The column compares case-, accent- and trailing-space-insensitively: never take another object's row.
			throw new InvalidArgument( sprintf( 'The ledger reference %s collides with %s already in this batch.', $ref, $row['object_ref'] ) );
		}
		$row_id = (int) $row['id'];
		$state  = (string) $row['state'];
		if ( null !== $subject ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET subject_hash = %s WHERE id = %d AND subject_hash IS NULL', $table, $subject, $row_id ) );
		}
		if ( 'write_failed' === $state ) {
			// A new row starts as "write_failed" (= no trusted snapshot yet), so a crash before the snapshot is stored is retried.
			if ( ! $this->capture( $b, $adapter, $row_id, $ref ) ) {
				// Another writer stored the snapshot of this object first; it stays (the first snapshot of a batch wins).
				$state = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT state FROM %i WHERE id = %d', $table, $row_id ) );
				if ( ! in_array( $state, array( 'captured', 'written' ), true ) ) {
					throw new BatchBusy( sprintf( 'The ledger row of %s is already in state "%s".', $ref, $state ) );
				}
			}
		} elseif ( ! in_array( $state, array( 'captured', 'written' ), true ) ) {
			throw new BatchBusy( sprintf( 'The ledger row of %s is already in state "%s".', $ref, $state ) );
		}
		FaultInjector::at( $this->d, 'ledger_after_capture', array( 'row' => $row_id ) );
		call_user_func( $write );
		FaultInjector::at( $this->d, 'ledger_after_write', array( 'row' => $row_id ) );
		$post = $adapter->fingerprint( $ref );
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET state = 'written', post_fp = %s, updated_at = %s WHERE id = %d AND state IN ('captured', 'written')", $table, null === $post ? '' : $post, gmdate( 'Y-m-d H:i:s' ), $row_id ) );
	}

	/**
	 * Capture and store the snapshot of an object.
	 *
	 * @param Batch                    $b        Batch.
	 * @param SnapshotAdapterInterface $adapter  Adapter.
	 * @param int                      $rowId    Row.
	 * @param string                   $ref      Reference.
	 * @return bool False when the row was no longer "write_failed": another writer stored its snapshot first.
	 * @throws SnapshotFailed When the snapshot cannot be taken or stored.
	 */
	private function capture( Batch $b, SnapshotAdapterInterface $adapter, int $rowId, string $ref ): bool {
		global $wpdb;
		$table = $this->t( 'ledger' );
		try {
			$snap = $adapter->capture( $ref );
			// One read of the object when the adapter can fingerprint its snapshot (the pair then also cannot disagree).
			$fp = null !== $snap && $adapter instanceof SnapshotFingerprintInterface ? $adapter->fingerprintOf( $snap ) : $adapter->fingerprint( $ref );
			if ( null !== $snap ) {
				list( $stored, $enc ) = SnapshotCodec::encode( $snap );
				if ( '' === $stored ) {
					// Stored as nothing it would read as "the object did not exist" and be deleted by a rollback.
					throw new \RuntimeException( 'The snapshot cannot be stored as JSON (INF/NAN, recursion or nesting too deep).' );
				}
			} else {
				$stored = null;
				$enc    = 0;
			}
			$bytes = null === $stored ? 0 : strlen( $stored );
			$ok    = $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET snapshot = NULLIF(%s, ''), snap_enc = %d, snapshot_fp = %s, snap_bytes = %d, state = 'captured', updated_at = %s WHERE id = %d AND state = 'write_failed'",
					$table,
					$stored,
					$enc,
					null === $fp ? '' : $fp,
					$bytes,
					gmdate( 'Y-m-d H:i:s' ),
					$rowId
				)
			);
			if ( false === $ok ) {
				throw new \RuntimeException( $wpdb->last_error );
			}
		} catch ( \Throwable $e ) {
			// Never demotes a row another writer captured or wrote meanwhile.
			$wpdb->query( $wpdb->prepare( "UPDATE %i SET state = 'write_failed', updated_at = %s WHERE id = %d AND state = 'write_failed'", $table, gmdate( 'Y-m-d H:i:s' ), $rowId ) );
			Logger::log(
				Logger::ERROR,
				'ledger.snapshot_failed',
				array(
					'object_type' => 'ledger_batch',
					'object_id'   => (string) $b->id,
					'context'     => array(
						'ref'   => $ref,
						'error' => $e->getMessage(),
					),
				)
			); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
			throw new SnapshotFailed( 'Snapshot of ' . $ref . ' failed, the object was not written: ' . $e->getMessage(), 0, $e );
		}
		if ( 1 !== $ok ) {
			return false;
		}
		// An expired batch keeps 0 bytes (its rows are deleted), so a batch that expired meanwhile is not counted.
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET object_count = object_count + 1, snapshot_bytes = snapshot_bytes + %d WHERE id = %d AND status IN ('open', 'committed')", $this->t( 'ledger_batches' ), $bytes, $b->id ) );
		return true;
	}

	/**
	 * Set values of an object's stored snapshot that its fingerprint does not cover, such as what the batch writes into
	 * the object: the snapshot is taken once per batch, so a later write of the same object can only update those.
	 *
	 * @param Batch  $b         Batch (open or committed, within its retention).
	 * @param string $adapterId Adapter id.
	 * @param string $ref       Object reference.
	 * @param array  $values    Top-level keys of the snapshot to set.
	 * @return bool Whether the stored snapshot holds the values; false when the object has no snapshot in the batch or
	 *              the batch takes no more writes.
	 * @throws InvalidArgument When the values would change the fingerprint of the snapshot.
	 */
	public function amendSnapshot( Batch $b, string $adapterId, string $ref, array $values ): bool {
		global $wpdb;
		DryRunGuard::assertWritable( 'Ledger::amendSnapshot' );
		$now = $this->batch( $b->id );
		if ( ! $now || ! in_array( $now->status, array( 'open', 'committed' ), true ) || $now->isExpired() ) {
			return false;
		}
		$table = $this->t( 'ledger' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT id, snapshot, snap_enc, snap_bytes, snapshot_fp FROM %i WHERE batch_id = %d AND adapter = %s AND object_ref = %s AND state IN ('captured', 'written')", $table, $b->id, $adapterId, $ref ), ARRAY_A );
		$snap  = $row ? SnapshotCodec::decode( null === $row['snapshot'] ? null : (string) $row['snapshot'], (int) $row['snap_enc'] ) : null;
		if ( null === $snap ) {
			return false;
		}
		$new     = array_merge( $snap, $values );
		$adapter = AdapterRegistry::get( $this->d, $adapterId );
		if ( $adapter instanceof SnapshotFingerprintInterface && $adapter->fingerprintOf( $new ) !== (string) $row['snapshot_fp'] ) {
			throw new InvalidArgument( 'amendSnapshot() may only change values the fingerprint does not cover.' );
		}
		list( $stored, $enc ) = SnapshotCodec::encode( $new );
		if ( '' === $stored ) {
			throw new InvalidArgument( 'amendSnapshot() values cannot be stored as JSON.' );
		}
		if ( $stored === (string) $row['snapshot'] ) {
			return true;
		}
		$old   = (int) $row['snap_bytes'];
		$bytes = strlen( $stored );
		$n     = $wpdb->query( $wpdb->prepare( "UPDATE %i SET snapshot = %s, snap_enc = %d, snap_bytes = %d, updated_at = %s WHERE id = %d AND snap_bytes = %d AND state IN ('captured', 'written')", $table, $stored, $enc, $bytes, gmdate( 'Y-m-d H:i:s' ), (int) $row['id'], $old ) );
		if ( 1 !== $n ) {
			return false;
		}
		// The batch counts the bytes of its stored snapshots (quota).
		if ( $bytes > $old ) {
			$wpdb->query( $wpdb->prepare( "UPDATE %i SET snapshot_bytes = snapshot_bytes + %d WHERE id = %d AND status IN ('open', 'committed')", $this->t( 'ledger_batches' ), $bytes - $old, $b->id ) );
		} elseif ( $bytes < $old ) {
			$wpdb->query( $wpdb->prepare( "UPDATE %i SET snapshot_bytes = GREATEST(snapshot_bytes, %d) - %d WHERE id = %d AND status IN ('open', 'committed')", $this->t( 'ledger_batches' ), $old - $bytes, $old - $bytes, $b->id ) );
		}
		return true;
	}

	/**
	 * Raw ledger row.
	 *
	 * @param int $rowId Row.
	 * @return array|null
	 */
	public function rowData( int $rowId ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->t( 'ledger' ), $rowId ), ARRAY_A );
		return $row ? $row : null;
	}

	/**
	 * Compare the object's current state with the snapshot taken for the row.
	 *
	 * @param int $rowId Row.
	 * @return string unchanged|changed|gone
	 * @throws InvalidArgument For an unknown row or adapter.
	 */
	public function currentVsSnapshot( int $rowId ): string {
		$row = $this->rowData( $rowId );
		if ( ! $row ) {
			throw new InvalidArgument( 'Unknown ledger row.' );
		}
		$adapter = AdapterRegistry::get( $this->d, (string) $row['adapter'] );
		if ( ! $adapter ) {
			throw new InvalidArgument( 'Unknown adapter ' . $row['adapter'] );
		}
		$now = $adapter->fingerprint( (string) $row['object_ref'] );
		$cur = null === $now ? '' : $now;
		if ( '' === $cur && '' !== (string) $row['snapshot_fp'] ) {
			return 'gone';
		}
		return $cur === (string) $row['snapshot_fp'] ? 'unchanged' : 'changed';
	}

	/**
	 * Start a rollback job for a batch.
	 *
	 * @param int   $id   Batch.
	 * @param array $opts exclusive_group (string), force_rows (int[]), inline_s (int).
	 * @return int Rollback job id.
	 * @throws RollbackRejected not_found, already_rolled_back or expired.
	 * @throws BatchNotRollbackable For batches with rollbackable = false (or without snapshots).
	 * @throws BatchBusy When rolling back and force_rows were passed.
	 * @throws \RuntimeException When the status update fails.
	 */
	public function rollbackBatch( int $id, array $opts = array() ): int {
		global $wpdb;
		$batch = $this->batch( $id );
		if ( ! $batch ) {
			throw new RollbackRejected( 'not_found', 'The batch does not exist.' );
		}
		if ( ! $batch->rollbackable || ! $batch->snapshots ) {
			throw new BatchNotRollbackable( 'This batch has no rollback point.' );
		}
		$force = array_values( array_unique( array_map( 'intval', (array) ( $opts['force_rows'] ?? array() ) ) ) );
		if ( 'rolling_back' === $batch->status ) {
			if ( $this->finishStuckRollbacks( $id ) > 0 ) {
				return $this->rollbackBatch( $id, $opts ); // Its job had ended without setting the status: re-evaluate.
			}
			if ( $force ) {
				throw new BatchBusy( 'A rollback of this batch is running.' );
			}
			return (int) $batch->rollback_job_id;
		}
		if ( $batch->isExpired() ) {
			throw new RollbackRejected( 'expired', 'The retention period has passed: this batch can no longer be rolled back.' );
		}
		if ( 'rolled_back' === $batch->status ) {
			throw new RollbackRejected( 'already_rolled_back', 'This batch has already been rolled back.' );
		}
		$table = $this->t( 'ledger_batches' );
		// The status and the id of its job are stored in one transaction: nobody sees a rollback without its job, and a
		// process that dies in between leaves the batch as it was.
		LogMaintenance::holdTrims(); // Queuing the job logs: no log trim inside this transaction.
		$wpdb->query( 'START TRANSACTION' );
		$n = $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'rolling_back', rollback_job_id = NULL WHERE id = %d AND status IN ('open', 'committed', 'rolled_back_partial')", $table, $id ) );
		if ( 1 !== $n ) {
			$wpdb->query( 'ROLLBACK' );
			LogMaintenance::releaseTrims();
			if ( false === $n ) {
				throw new \RuntimeException( 'Could not start the rollback: ' . $wpdb->last_error );
			}
			return $this->rollbackBatch( $id, $opts ); // Lost a race: re-evaluate.
		}
		try {
			// Queued, not run yet: the batch names its job before the job can finish the batch.
			$job = ( new Engine( $this->d ) )->enqueue(
				RollbackJob::TYPE,
				array(
					'batch_id'        => $id,
					'force_rows'      => $force,
					'exclusive_group' => (string) ( $opts['exclusive_group'] ?? '' ),
				)
			);
			if ( false === $wpdb->update( $table, array( 'rollback_job_id' => $job ), array( 'id' => $id ), array( '%d' ), array( '%d' ) ) ) {
				throw new \RuntimeException( 'Could not record the rollback job: ' . $wpdb->last_error );
			}
		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );
			// Tables without transactions kept the flip: undo it (a later rollback has its job id stored).
			$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = %s WHERE id = %d AND status = 'rolling_back' AND rollback_job_id IS NULL", $table, $batch->status, $id ) );
			LogMaintenance::releaseTrims();
			throw $e;
		}
		$wpdb->query( 'COMMIT' );
		LogMaintenance::releaseTrims();
		$this->announce( $id, 'rolling_back', $batch->type, $batch->status );
		if ( (int) ( $opts['inline_s'] ?? 0 ) > 0 && Engine::inlineAllowed( $this->d ) ) {
			InlineDriver::advanceFor( $this->d, $job, (int) $opts['inline_s'], 0 );
		}
		return $job;
	}

	/**
	 * Set the final status of batches left "rolling_back" although their rollback job ended or no longer exists: the
	 * process died between the job's last update and RollbackJob::finish(), or that status update failed. Nothing else
	 * leaves "rolling_back", and such a batch could never be rolled back, force-restored or expired again.
	 *
	 * @param int $batchId One batch, or 0 for every such batch (100 per call).
	 * @return int Batches whose status was set.
	 */
	public function finishStuckRollbacks( int $batchId = 0 ): int {
		global $wpdb;
		$terminal = "'" . implode( "', '", Job::TERMINAL ) . "'"; // Constants, not user input.
		$sql      = "SELECT b.id FROM %i b LEFT JOIN %i j ON j.id = b.rollback_job_id WHERE b.status = 'rolling_back' AND (j.id IS NULL OR j.status IN ({$terminal}))";
		$args     = array( $this->t( 'ledger_batches' ), Schema::table( $this->d, 'jobs' ) );
		if ( $batchId > 0 ) {
			$sql   .= ' AND b.id = %d';
			$args[] = $batchId;
		}
		$ids = (array) $wpdb->get_col( $wpdb->prepare( $sql . ' ORDER BY b.id LIMIT 100', $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- fixed fragments.
		$n   = 0;
		foreach ( $ids as $id ) {
			$batch = $this->batch( (int) $id );
			$to    = $batch ? $this->refreshBatchStatus( $batch, array( 'rolling_back' ) ) : '';
			if ( ! $batch || '' === $to ) {
				continue;
			}
			++$n;
			Logger::log(
				Logger::WARNING,
				'ledger.rollback_recovered',
				array(
					'object_type' => 'ledger_batch',
					'object_id'   => (string) $id,
					'context'     => array(
						'status' => $to,
						'job'    => $batch->rollback_job_id,
					),
				)
			); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
		}
		return $n;
	}

	/**
	 * Restore one conflicting object by hand (the UI has already asked for confirmation).
	 *
	 * @param int  $rowId  Row.
	 * @param bool $confirm Must be true.
	 * @return void
	 * @throws InvalidArgument Without confirmation or for an unknown row.
	 * @throws BatchBusy When the batch is rolling back.
	 * @throws RollbackRejected When the batch is past its retention.
	 * @throws RestoreFailed When the adapter cannot restore or the object no longer exists.
	 */
	public function forceRestore( int $rowId, bool $confirm = false ): void {
		if ( ! $confirm ) {
			throw new InvalidArgument( 'forceRestore() needs confirm = true.' );
		}
		$row = $this->rowData( $rowId );
		if ( ! $row ) {
			throw new InvalidArgument( 'Unknown ledger row.' );
		}
		$batch = $this->batch( (int) $row['batch_id'] );
		if ( ! $batch || 'rolling_back' === $batch->status ) {
			throw new BatchBusy( 'A rollback of this batch is running.' );
		}
		if ( $batch->isExpired() ) {
			throw new RollbackRejected( 'expired', 'The retention period has passed.' );
		}
		if ( ! in_array( (string) $row['state'], array( 'conflict', 'restore_failed' ), true ) ) {
			throw new InvalidArgument( 'Only a conflicting row can be force-restored (state is ' . $row['state'] . ').' );
		}
		$state = $this->restoreRow( $row, true );
		if ( in_array( $state, array( 'forced', 'gone' ), true ) ) {
			// Never out of "rolling_back": a rollback that started meanwhile sets the status when it finishes.
			$this->refreshBatchStatus( $batch, array( 'rolled_back_partial', 'committed', 'open' ) );
		}
		if ( 'gone' === $state ) {
			throw new RestoreFailed( 'The object no longer exists, so it was not restored.' );
		}
		if ( 'forced' !== $state ) {
			throw new RestoreFailed( 'The object could not be restored.' );
		}
	}

	/**
	 * Restore the object of a row and record the outcome (shared by rollback and forceRestore).
	 *
	 * @param array $row    Raw ledger row.
	 * @param bool  $forced Whether this is a forced restore of a conflict.
	 * @return string forced|rolled_back|restore_failed|gone
	 */
	public function restoreRow( array $row, bool $forced ): string {
		$adapter = AdapterRegistry::get( $this->d, (string) $row['adapter'] );
		if ( ! $adapter ) {
			return $this->setState( (int) $row['id'], 'restore_failed' );
		}
		return $this->restoreRowWith( $row, $forced, $adapter->fingerprint( (string) $row['object_ref'] ) );
	}

	/**
	 * restoreRow() for a caller that has just read the object's current fingerprint (the rollback job), so the object is
	 * not read twice.
	 *
	 * @param array       $row     Raw ledger row.
	 * @param bool        $forced  Whether this is a forced restore of a conflict.
	 * @param string|null $current Current fingerprint of the object (null: it does not exist).
	 * @return string forced|rolled_back|restore_failed|gone
	 */
	public function restoreRowWith( array $row, bool $forced, ?string $current ): string {
		global $wpdb;
		$adapter = AdapterRegistry::get( $this->d, (string) $row['adapter'] );
		$ref     = (string) $row['object_ref'];
		if ( ! $adapter ) {
			return $this->setState( (int) $row['id'], 'restore_failed' );
		}
		$post = $row['post_fp'];
		if ( null === $current && '' !== (string) $post ) {
			return $this->setState( (int) $row['id'], 'gone' ); // Deleted after the batch: never recreated (AC-005-4).
		}
		$snapshot = SnapshotCodec::decode( $row['snapshot'], (int) $row['snap_enc'] );
		if ( null === $snapshot && '' !== (string) $row['snapshot_fp'] ) {
			// The object existed but its snapshot is lost (erased or unreadable): restoring "absent" would delete it.
			$this->logRestoreFailed( $row, 'The snapshot of the object is missing or unreadable.' );
			return $this->setState( (int) $row['id'], 'restore_failed' );
		}
		LogMaintenance::holdTrims(); // An adapter may log while it restores: no log trim inside the transaction.
		try {
			// A restore that throws or dies half-way leaves a database-backed object as the batch left it, so the next pass
			// restores it again instead of taking the half-restored object for someone else's change.
			$wpdb->query( 'START TRANSACTION' );
			$adapter->restore( $ref, null === $snapshot ? array() : $snapshot );
			$wpdb->query( 'COMMIT' );
			FaultInjector::at( $this->d, 'rollback_after_restore', array( 'row' => (int) $row['id'] ) );
			$after = $adapter->fingerprint( $ref );
		} catch ( \Throwable $e ) {
			if ( $e instanceof \Rotosix\CatalogRelay\Vendor\Core\Testing\SimulatedKill ) {
				throw $e; // A dead process takes its open transaction with it.
			}
			$wpdb->query( 'ROLLBACK' );
			$this->logRestoreFailed( $row, $e->getMessage() );
			return $this->setState( (int) $row['id'], 'restore_failed' );
		} finally {
			LogMaintenance::releaseTrims();
		}
		if ( ( null === $after ? '' : $after ) !== (string) $row['snapshot_fp'] ) {
			return $this->setState( (int) $row['id'], 'restore_failed' );
		}
		if ( $forced ) {
			$this->logForcedRestore( $row );
		}
		return $this->setState( (int) $row['id'], $forced ? 'forced' : 'rolled_back' );
	}

	/**
	 * Log a restore that failed.
	 *
	 * @param array  $row   Raw ledger row.
	 * @param string $error Reason.
	 * @return void
	 */
	private function logRestoreFailed( array $row, string $error ): void {
		Logger::log(
			Logger::ERROR,
			'ledger.restore_failed',
			array(
				'object_type' => 'ledger_batch',
				'object_id'   => (string) $row['batch_id'],
				'context'     => array(
					'ref'   => (string) $row['object_ref'],
					'error' => $error,
				),
			)
		); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
	}

	/**
	 * Audit event of a forced restore (AC-005-3).
	 *
	 * @param array $row Raw ledger row.
	 * @param array $ctx Extra log context.
	 * @return void
	 */
	public function logForcedRestore( array $row, array $ctx = array() ): void {
		Logger::log(
			Logger::WARNING,
			'ledger.force_restore',
			array(
				'object_type' => 'ledger_batch',
				'object_id'   => (string) $row['batch_id'],
				'context'     => array_merge(
					array(
						'row'     => (int) $row['id'],
						'adapter' => $row['adapter'],
						'ref'     => (string) $row['object_ref'],
					),
					$ctx
				),
			)
		); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
	}

	/**
	 * Set a row state.
	 *
	 * @param int    $rowId Row.
	 * @param string $state State.
	 * @return string The state.
	 */
	public function setState( int $rowId, string $state ): string {
		global $wpdb;
		$wpdb->update(
			$this->t( 'ledger' ),
			array(
				'state'      => $state,
				'updated_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => $rowId )
		); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
		return $state;
	}

	/**
	 * Derive the final status of a batch after a rollback pass or a forced restore: every row restored (or gone) means
	 * rolled_back, anything left over means rolled_back_partial.
	 *
	 * @param Batch    $batch Batch.
	 * @param string[] $from  Statuses the batch may leave (only the rollback job leaves "rolling_back").
	 * @return string The new status, or '' when the batch was not in one of $from or the update failed.
	 */
	public function refreshBatchStatus( Batch $batch, array $from = array( 'rolling_back', 'rolled_back_partial', 'committed', 'open' ) ): string {
		global $wpdb;
		$left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE batch_id = %d AND state IN ('written', 'captured', 'conflict', 'restore_failed')", $this->t( 'ledger' ), $batch->id ) );
		$to   = 0 === $left ? 'rolled_back' : 'rolled_back_partial';
		return $this->setBatchStatus( $batch->id, $from, $to, array( 'summary_json' => $this->summaryWith( $batch, array( 'rollback_remaining' => $left ) ) ) ) ? $to : '';
	}

	/**
	 * Merge keys into the stored summary.
	 *
	 * @param Batch $batch Batch.
	 * @param array $extra Keys to add.
	 * @return string JSON.
	 */
	private function summaryWith( Batch $batch, array $extra ): string {
		return (string) wp_json_encode( array_merge( $batch->summary, $extra ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	/**
	 * End a batch's life: status expired, snapshots deleted, summary kept (design 5.5, Q2).
	 *
	 * @param int   $id     Batch.
	 * @param float $budget Seconds for deleting its rows; the cleanup deletes what is left over.
	 * @return bool True when this call expired it; false when it was already expired or does not exist.
	 * @throws BatchBusy While a rollback is running.
	 * @throws \RuntimeException When a quarantined object could not be purged (its row must keep pointing at it).
	 */
	public function expireBatch( int $id, float $budget = self::DELETE_BUDGET ): bool {
		global $wpdb;
		$batch = $this->batch( $id );
		if ( ! $batch || 'expired' === $batch->status ) {
			return false;
		}
		if ( 'rolling_back' === $batch->status ) {
			throw new BatchBusy( 'A rollback of this batch is running.' );
		}
		$this->purgeQuarantined( $id );
		$counts = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT state, COUNT(*) AS n FROM %i WHERE batch_id = %d GROUP BY state', $this->t( 'ledger' ), $id ), ARRAY_A ) as $r ) {
			$counts[ $r['state'] ] = (int) $r['n'];
		}
		// The status is replaced by "expired": the summary keeps how the batch ended (a rollback, for instance).
		$summary = $this->summaryWith(
			$batch,
			array(
				'rows_by_state'        => $counts,
				'status_before_expiry' => $batch->status,
			)
		);
		$wpdb->query( 'START TRANSACTION' );
		$n = $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'expired', expires_at = UTC_TIMESTAMP(), snapshot_bytes = 0, summary_json = %s WHERE id = %d AND status NOT IN ('expired', 'rolling_back')", $this->t( 'ledger_batches' ), $summary, $id ) );
		if ( 1 === $n ) {
			$wpdb->query( 'COMMIT' );
		} else {
			$wpdb->query( 'ROLLBACK' );
			return false;
		}
		$this->deleteRows( $id, $budget );
		$this->announce( $id, 'expired', $batch->type, $batch->status );
		Logger::log(
			Logger::INFO,
			'ledger.batch_expired',
			array(
				'object_type' => 'ledger_batch',
				'object_id'   => (string) $id,
				'context'     => array( 'rows' => $counts ),
			)
		);
		return true;
	}

	/**
	 * Delete the ledger rows of an expired batch in batches of 1000 within a time budget (rows in PARKED_STATES stay).
	 *
	 * @param int   $id     Batch.
	 * @param float $budget Seconds.
	 * @return bool True when no rows are left.
	 */
	public function deleteRows( int $id, float $budget ): bool {
		global $wpdb;
		$start = microtime( true );
		do {
			$n = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE batch_id = %d AND state NOT IN (%s, %s, %s) LIMIT %d', $this->t( 'ledger' ), $id, self::PARKED_STATES[0], self::PARKED_STATES[1], self::PARKED_STATES[2], self::DELETE_BATCH ) );
			if ( $n < self::DELETE_BATCH ) {
				return true;
			}
		} while ( microtime( true ) - $start < $budget );
		return false;
	}

	/**
	 * Physically purge all quarantined rows of a batch (before it expires).
	 *
	 * @param int $id Batch.
	 * @return void
	 * @throws \RuntimeException When one is left (its adapter is not registered in this request, or it failed), or a crash
	 *                           left one "quarantining" or "releasing" (the object may be parked; neither is purged).
	 */
	private function purgeQuarantined( int $id ): void {
		global $wpdb;
		$sql = "SELECT id FROM %i WHERE batch_id = %d AND state = 'quarantined'";
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( $sql, $this->t( 'ledger' ), $id ) ) as $row_id ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed string.
			$this->purgeRow( (int) $row_id );
		}
		$left = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE batch_id = %d AND state IN (%s, %s, %s)', $this->t( 'ledger' ), $id, self::PARKED_STATES[0], self::PARKED_STATES[1], self::PARKED_STATES[2] ) );
		if ( $left > 0 ) {
			// Deleting their rows would leave the parked objects behind for good: the cleanup tries again tomorrow.
			throw new \RuntimeException( sprintf( '%d quarantined objects of batch %d could not be purged.', $left, $id ) );
		}
	}

	/**
	 * Quarantine objects (physical move by the adapter) and record each outcome.
	 *
	 * @param Batch    $b         Batch.
	 * @param string   $adapterId Quarantine-capable adapter.
	 * @param string[] $refs      Object references.
	 * @param string   $until     UTC expiry of the quarantine (capped by the batch expiry); default: the batch expiry or the retention period.
	 * @return array ref => {moved:bool, detail:string, state:string}
	 * @throws InvalidArgument When the adapter cannot quarantine.
	 */
	public function quarantine( Batch $b, string $adapterId, array $refs, string $until = '' ): array {
		global $wpdb;
		$adapter = AdapterRegistry::get( $this->d, $adapterId );
		if ( ! $adapter instanceof QuarantineAdapterInterface ) {
			throw new InvalidArgument( sprintf( 'Adapter "%s" does not support quarantine.', $adapterId ) );
		}
		$limit = $until ? self::datetime( $until ) : gmdate( 'Y-m-d H:i:s', time() + max( 1, (int) $this->d->ledgerRetentionDays ) * DAY_IN_SECONDS );
		if ( null !== $b->expires_at && $b->expires_at < $limit ) {
			$limit = $b->expires_at;
		}
		$out = array();
		foreach ( $refs as $ref ) {
			$ref    = (string) $ref;
			$row    = $this->quarantineRow( $b, $adapterId, $ref );
			$failed = '';
			if ( ! $row ) {
				try {
					$this->guardedWrite( $b, $adapterId, $ref, '__return_null' );
				} catch ( \Throwable $e ) {
					if ( $e instanceof \Rotosix\CatalogRelay\Vendor\Core\Testing\SimulatedKill ) {
						throw $e;
					}
					$failed = $e->getMessage(); // One object that cannot be snapshotted does not stop the others (AC-005-11).
				}
				$row = $this->quarantineRow( $b, $adapterId, $ref );
			}
			if ( '' !== $failed ) {
				$out[ $ref ] = array(
					'moved'  => false,
					'detail' => $failed,
					'state'  => $row ? (string) $row['state'] : 'missing',
				); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
				continue;
			}
			$resume = $row && 'quarantining' === $row['state']; // A process died during the move: ask the adapter again.
			if ( ! $row || ! ( $resume || in_array( $row['state'], array( 'written', 'captured' ), true ) ) ) {
				$out[ $ref ] = array(
					'moved'  => false,
					'detail' => 'row_state_' . ( $row ? $row['state'] : 'missing' ),
					'state'  => $row ? (string) $row['state'] : 'missing',
				); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
				continue;
			}
			// Recorded before the move: a process that dies after it leaves "quarantining", which neither a rollback restores
			// nor the cleanup forgets, instead of a "written" row whose object is gone.
			if ( ! $resume && ! $this->moveState( (int) $row['id'], (string) $row['state'], 'quarantining' ) ) {
				$out[ $ref ] = array(
					'moved'  => false,
					'detail' => 'row_changed',
					'state'  => (string) $row['state'],
				); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
				continue;
			}
			try {
				$res    = $adapter->quarantine( $ref );
				$moved  = ! empty( $res['moved'] );
				$detail = (string) ( $res['detail'] ?? '' );
			} catch ( \Throwable $e ) {
				if ( $e instanceof \Rotosix\CatalogRelay\Vendor\Core\Testing\SimulatedKill ) {
					throw $e;
				}
				$moved  = false;
				$detail = $e->getMessage();
			}
			$state = $resume ? 'quarantining' : (string) $row['state']; // A resumed row's earlier state is not known.
			if ( $moved ) {
				$n     = $wpdb->query( $wpdb->prepare( "UPDATE %i SET state = 'quarantined', quarantine_until = %s, updated_at = %s WHERE id = %d AND state = 'quarantining'", $this->t( 'ledger' ), $limit, gmdate( 'Y-m-d H:i:s' ), (int) $row['id'] ) );
				$state = 1 === $n ? 'quarantined' : 'quarantining';
			} elseif ( ! $resume ) {
				$this->moveState( (int) $row['id'], 'quarantining', $state );
			}
			$out[ $ref ] = array(
				'moved'  => $moved,
				'detail' => $detail,
				'state'  => $state,
			);
		}
		return $out;
	}

	/**
	 * The ledger row of an object for quarantine().
	 *
	 * @param Batch  $b         Batch.
	 * @param string $adapterId Adapter id.
	 * @param string $ref       Object reference.
	 * @return array|null id, state; null also for the row of a reference that only matches by collation.
	 */
	private function quarantineRow( Batch $b, string $adapterId, string $ref ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, state, object_ref FROM %i WHERE batch_id = %d AND adapter = %s AND object_ref = %s', $this->t( 'ledger' ), $b->id, $adapterId, $ref ), ARRAY_A );
		return $row && (string) $row['object_ref'] === $ref ? $row : null;
	}

	/**
	 * Bring a quarantined object back before its quarantine expires.
	 *
	 * @param int $rowId Row ("quarantined", or "releasing" left by a release that died).
	 * @return void
	 * @throws InvalidArgument When the row is not quarantined.
	 * @throws RestoreFailed When its snapshot is lost.
	 * @throws \RuntimeException When the release could not be recorded.
	 */
	public function release( int $rowId ): void {
		$row = $this->rowData( $rowId );
		if ( ! $row || ! in_array( $row['state'], array( 'quarantined', 'releasing' ), true ) ) {
			throw new InvalidArgument( 'The row is not quarantined.' );
		}
		$adapter = AdapterRegistry::get( $this->d, (string) $row['adapter'] );
		if ( ! $adapter instanceof QuarantineAdapterInterface ) {
			throw new InvalidArgument( 'The adapter cannot release.' );
		}
		$snapshot = SnapshotCodec::decode( $row['snapshot'], (int) $row['snap_enc'] );
		if ( null === $snapshot && '' !== (string) $row['snapshot_fp'] ) {
			throw new RestoreFailed( 'The snapshot of the quarantined object is missing or unreadable.' );
		}
		// "releasing" first: a process that dies after the adapter brought the object back leaves a row the expiry does not
		// purge (a release() of it is retried); "quarantined" again when the adapter fails.
		if ( 'quarantined' === $row['state'] && ! $this->moveState( $rowId, 'quarantined', 'releasing' ) ) {
			throw new InvalidArgument( 'The row is not quarantined.' );
		}
		try {
			$adapter->release( (string) $row['object_ref'], null === $snapshot ? array() : $snapshot );
		} catch ( \Throwable $e ) {
			if ( 'quarantined' === $row['state'] && ! $e instanceof \Rotosix\CatalogRelay\Vendor\Core\Testing\SimulatedKill ) {
				$this->moveState( $rowId, 'releasing', 'quarantined' ); // A resumed one stays: the object may be back already.
			}
			throw $e;
		}
		if ( ! $this->moveState( $rowId, 'releasing', 'restored' ) ) {
			throw new \RuntimeException( 'The released object could not be recorded as restored (the row stays "releasing").' );
		}
	}

	/**
	 * Conditional row state change.
	 *
	 * @param int    $rowId Row.
	 * @param string $from  Expected state.
	 * @param string $to    New state.
	 * @return bool Whether the row was in $from and is now in $to.
	 */
	private function moveState( int $rowId, string $from, string $to ): bool {
		global $wpdb;
		return 1 === $wpdb->query( $wpdb->prepare( 'UPDATE %i SET state = %s, updated_at = %s WHERE id = %d AND state = %s', $this->t( 'ledger' ), $to, gmdate( 'Y-m-d H:i:s' ), $rowId, $from ) );
	}

	/**
	 * Physically purge one quarantined row (expiry).
	 *
	 * @param int $rowId Row.
	 * @return bool
	 */
	public function purgeRow( int $rowId ): bool {
		global $wpdb;
		$row = $this->rowData( $rowId );
		if ( ! $row || 'quarantined' !== $row['state'] ) {
			return false;
		}
		$adapter = AdapterRegistry::get( $this->d, (string) $row['adapter'] );
		if ( ! $adapter instanceof QuarantineAdapterInterface ) {
			return false;
		}
		$snapshot = SnapshotCodec::decode( $row['snapshot'], (int) $row['snap_enc'] );
		$adapter->purge( (string) $row['object_ref'], null === $snapshot ? array() : $snapshot );
		$n     = $wpdb->update(
			$this->t( 'ledger' ),
			array(
				'state'      => 'purged',
				'snapshot'   => null,
				'snap_enc'   => 0,
				'snap_bytes' => 0,
				'updated_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array(
				'id'    => $rowId,
				'state' => 'quarantined',
			)
		); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
		$bytes = (int) $row['snap_bytes'];
		if ( 1 === $n && $bytes > 0 ) {
			// The batch counts the bytes of its stored snapshots (quota).
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET snapshot_bytes = GREATEST(snapshot_bytes, %d) - %d WHERE id = %d', $this->t( 'ledger_batches' ), $bytes, $bytes, (int) $row['batch_id'] ) );
		}
		return true;
	}

	/**
	 * Read-only keyset page of a batch's rows (ascending id).
	 *
	 * @param int   $batchId Batch.
	 * @param array $q       states, adapter, after_id, limit (max 500, default 100), with_snapshot (default false).
	 * @return RowPage
	 */
	public function rows( int $batchId, array $q = array() ): RowPage {
		global $wpdb;
		$page  = new RowPage();
		$limit = isset( $q['limit'] ) ? max( 1, min( 500, (int) $q['limit'] ) ) : 100;
		$after = isset( $q['after_id'] ) ? (int) $q['after_id'] : 0;
		$snap  = ! empty( $q['with_snapshot'] );
		$batch = $this->batch( $batchId );
		if ( ! $batch || $batch->isExpired() ) {
			return $page; // Also before the cleanup reached it: past the retention period the snapshots are gone (R2).
		}
		$cols  = 'id, adapter, object_ref, state, snapshot_fp, post_fp, quarantine_until' . ( $snap ? ', snapshot, snap_enc' : '' );
		$where = 'batch_id = %d AND id > %d';
		$args  = array( $this->t( 'ledger' ), $batchId, $after );
		if ( ! empty( $q['states'] ) ) {
			$states = array_values( array_map( 'strval', (array) $q['states'] ) );
			$where .= ' AND state IN (' . implode( ', ', array_fill( 0, count( $states ), '%s' ) ) . ')';
			$args   = array_merge( $args, $states );
		}
		if ( ! empty( $q['adapter'] ) ) {
			$where .= ' AND adapter = %s';
			$args[] = (string) $q['adapter'];
		}
		$args[] = $limit + 1;
		$sql    = "SELECT {$cols} FROM %i WHERE {$where} ORDER BY id ASC LIMIT %d"; // Columns and fragments are fixed strings.
		$rows   = (array) $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- fixed fragments.
		$more   = count( $rows ) > $limit;
		foreach ( array_slice( $rows, 0, $limit ) as $r ) {
			$row                   = new LedgerRow();
			$row->id               = (int) $r['id'];
			$row->adapter          = (string) $r['adapter'];
			$row->object_ref       = (string) $r['object_ref'];
			$row->state            = (string) $r['state'];
			$row->snapshot_fp      = (string) $r['snapshot_fp'];
			$row->post_fp          = isset( $r['post_fp'] ) ? (string) $r['post_fp'] : null;
			$row->quarantine_until = isset( $r['quarantine_until'] ) ? (string) $r['quarantine_until'] : null;
			if ( $snap ) {
				$row->snapshot = SnapshotCodec::decode( isset( $r['snapshot'] ) ? (string) $r['snapshot'] : null, (int) $r['snap_enc'] );
			}
			$page->rows[] = $row;
		}
		$page->next_after_id = ( $more && $page->rows ) ? $page->rows[ count( $page->rows ) - 1 ]->id : null;
		return $page;
	}

	/**
	 * Read-only keyset page of batches (descending id).
	 *
	 * @param array $q batch_type, status, rollbackable (only filters when the key is present), after_id, limit (max 100, default 25).
	 * @return BatchPage
	 */
	public function batches( array $q = array() ): BatchPage {
		global $wpdb;
		$limit = isset( $q['limit'] ) ? max( 1, min( 100, (int) $q['limit'] ) ) : 25;
		$where = '1 = 1';
		$args  = array( $this->t( 'ledger_batches' ) );
		if ( ! empty( $q['after_id'] ) ) {
			$where .= ' AND id < %d';
			$args[] = (int) $q['after_id'];
		}
		if ( ! empty( $q['batch_type'] ) ) {
			$where .= ' AND batch_type = %s';
			$args[] = (string) $q['batch_type'];
		}
		if ( ! empty( $q['status'] ) ) {
			$where .= ' AND status = %s';
			$args[] = (string) $q['status'];
		}
		if ( array_key_exists( 'rollbackable', $q ) ) {
			$where .= ' AND rollbackable = %d';
			$args[] = $q['rollbackable'] ? 1 : 0;
		}
		$args[] = $limit + 1;
		$sql    = "SELECT * FROM %i WHERE {$where} ORDER BY id DESC LIMIT %d";
		$rows   = (array) $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- fixed fragments.
		$more   = count( $rows ) > $limit;
		$page   = new BatchPage();
		foreach ( array_slice( $rows, 0, $limit ) as $r ) {
			$page->batches[] = Batch::fromRow( $r );
		}
		$page->next_after_id = ( $more && $page->batches ) ? $page->batches[ count( $page->batches ) - 1 ]->id : null;
		return $page;
	}
}
