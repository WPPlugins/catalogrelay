<?php
/**
 * Built-in job type core.ledger.rollback.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Ledger;

use Rotosix\CatalogRelay\Vendor\Core\Jobs\Chunk;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\ItemRef;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\ItemResult;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\Job;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\JobTypeInterface;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\ReconcileResult;
use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;
use Rotosix\CatalogRelay\Vendor\Core\Loader\Schema;
use Rotosix\CatalogRelay\Vendor\Core\Log\Logger;

/**
 * Rolls a batch back row by row. The ledger row state is the idempotency basis: a row that was restored is never touched
 * again, so a killed rollback resumes without repeating work (AC-005-5), and a second rollback of a finished batch writes nothing.
 */
final class RollbackJob implements JobTypeInterface {

	const TYPE = 'core.ledger.rollback';

	/**
	 * Product.
	 *
	 * @var ProductDescriptor
	 */
	private $d;

	/**
	 * Service.
	 *
	 * @var LedgerService
	 */
	private $ledger;

	/**
	 * Constructor.
	 *
	 * @param ProductDescriptor $d Product.
	 */
	public function __construct( ProductDescriptor $d ) {
		$this->d      = $d;
		$this->ledger = new LedgerService( $d );
	}

	/**
	 * Type id.
	 *
	 * @return string
	 */
	public function type(): string {
		return self::TYPE;
	}

	/**
	 * Cursor version.
	 *
	 * @return int
	 */
	public function cursorVersion(): int {
		return 1;
	}

	/**
	 * No older formats.
	 *
	 * @param int   $fromVersion Version.
	 * @param array $data        Data.
	 * @return array|null
	 */
	public function migrateCursor( int $fromVersion, array $data ): ?array {
		return null;
	}

	/**
	 * Optional exclusive group so a rollback queues FIFO behind the product's own write jobs (R1).
	 *
	 * @param array $params Params.
	 * @return string
	 */
	public function exclusiveGroup( array $params ): string {
		return isset( $params['exclusive_group'] ) ? substr( (string) $params['exclusive_group'], 0, 64 ) : '';
	}

	/**
	 * Options.
	 *
	 * @return array
	 */
	public function options(): array {
		return array(
			'budget_s'  => 8,
			'max_chunk' => 100,
		);
	}

	/**
	 * Next rows to roll back (keyset by id).
	 *
	 * @param Job   $job      Job.
	 * @param array $cursor   Cursor: after (row id), total.
	 * @param int   $maxItems Items per chunk.
	 * @return Chunk
	 */
	public function nextChunk( Job $job, array $cursor, int $maxItems ): Chunk {
		global $wpdb;
		$batch_id = (int) ( $job->params['batch_id'] ?? 0 );
		$after    = (int) ( $cursor['after'] ?? 0 );
		$table    = Schema::table( $this->d, 'ledger' );
		$total    = isset( $cursor['total'] ) ? (int) $cursor['total'] : (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE batch_id = %d AND state IN ('written', 'captured', 'conflict', 'restore_failed')", $table, $batch_id ) );
		$ids      = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE batch_id = %d AND id > %d AND state IN ('written', 'captured', 'conflict', 'restore_failed') ORDER BY id LIMIT %d", $table, $batch_id, $after, $maxItems ) );
		$items    = array();
		$last     = $after;
		foreach ( (array) $ids as $id ) {
			$items[] = new ItemRef( (string) $id, array( 'row' => (int) $id ) );
			$last    = (int) $id;
		}
		return new Chunk(
			$items,
			array(
				'after' => $last,
				'total' => $total,
			),
			count( $items ) < $maxItems,
			$total
		);
	}

	/**
	 * Roll back one row.
	 *
	 * @param Job     $job  Job.
	 * @param ItemRef $item Item.
	 * @return ItemResult
	 */
	public function processItem( Job $job, ItemRef $item ): ItemResult {
		$row = $this->ledger->rowData( (int) $item->payload['row'] );
		if ( ! $row || (int) ( $job->params['batch_id'] ?? 0 ) !== (int) $row['batch_id'] ) {
			return ItemResult::failed( 'row_missing', 'The ledger row no longer exists.' );
		}
		if ( in_array( $row['state'], LedgerService::KEEP_STATES, true ) ) {
			return ItemResult::done( (string) $row['state'] );
		}
		if ( ! in_array( $row['state'], LedgerService::RETRY_STATES, true ) ) {
			// The row left the rollback after it was selected (quarantined, purged, released ...): never restore from it.
			return ItemResult::skipped( 'state_' . $row['state'], 'The ledger row is no longer part of the rollback.' );
		}
		$adapter = AdapterRegistry::get( $this->d, (string) $row['adapter'] );
		if ( ! $adapter ) {
			$this->ledger->setState( (int) $row['id'], 'restore_failed' );
			return ItemResult::failed( 'adapter_missing', 'No adapter "' . $row['adapter'] . '" is registered.' );
		}
		$force   = in_array( (int) $row['id'], array_map( 'intval', (array) ( $job->params['force_rows'] ?? array() ) ), true );
		$current = $adapter->fingerprint( (string) $row['object_ref'] );
		$cur     = null === $current ? '' : $current;
		$post    = $row['post_fp'];
		$snap_fp = (string) $row['snapshot_fp'];
		if ( $cur === $snap_fp && ( null === $post || (string) $post === $snap_fp ) ) {
			// The object is as captured, and the batch either never wrote it (no post-write state, also in a row that became
			// a conflict meanwhile) or its write left the declared fields as they were: nothing to restore.
			$this->ledger->setState( (int) $row['id'], 'rolled_back' );
			return ItemResult::done( 'rolled_back' );
		}
		if ( null === $current && '' !== (string) $post ) {
			$this->ledger->setState( (int) $row['id'], 'gone' ); // Deleted after the batch: not recreated (AC-005-4).
			return ItemResult::done( 'gone' );
		}
		if ( null !== $post && $cur === (string) $post ) {
			$state = $this->ledger->restoreRowWith( $row, false, $current );
		} elseif ( $force ) {
			$state = $this->ledger->restoreRowWith( $row, true, $current );
		} else {
			$this->ledger->setState( (int) $row['id'], 'conflict' );
			return ItemResult::skipped( 'conflict', 'The object changed after the batch ran; skipped.' );
		}
		if ( in_array( $state, array( 'rolled_back', 'forced', 'gone' ), true ) ) {
			return ItemResult::done( $state );
		}
		return ItemResult::failed( 'restore_failed', 'The object could not be restored.' );
	}

	/**
	 * A row left "started": the restore may have happened without the state update.
	 *
	 * @param Job     $job  Job.
	 * @param ItemRef $item Item.
	 * @return int
	 */
	public function reconcile( Job $job, ItemRef $item ): int {
		$row = $this->ledger->rowData( (int) $item->payload['row'] );
		if ( ! $row ) {
			return ReconcileResult::INDETERMINATE;
		}
		if ( in_array( $row['state'], LedgerService::KEEP_STATES, true ) ) {
			return ReconcileResult::APPLIED;
		}
		$adapter = AdapterRegistry::get( $this->d, (string) $row['adapter'] );
		if ( ! $adapter || ! in_array( $row['state'], LedgerService::RETRY_STATES, true ) || (string) $row['snapshot_fp'] === (string) $row['post_fp'] ) {
			return ReconcileResult::NOT_APPLIED; // processItem() decides (and skips a row that left the rollback).
		}
		$current = $adapter->fingerprint( (string) $row['object_ref'] );
		if ( ( null === $current ? '' : $current ) === (string) $row['snapshot_fp'] ) {
			// Already restored before the process died. A listed row was restored as forced, as processItem() does with it,
			// unless the batch never wrote it (nothing was restored then).
			$unwritten = null === $row['post_fp'];
			$forced    = ! $unwritten && in_array( (int) $row['id'], array_map( 'intval', (array) ( $job->params['force_rows'] ?? array() ) ), true );
			if ( $forced ) {
				$this->ledger->logForcedRestore( $row, array( 'reconciled' => true ) ); // restoreRow() died before its own event.
			}
			$this->ledger->setState( (int) $row['id'], $forced ? 'forced' : 'rolled_back' );
			return ReconcileResult::APPLIED;
		}
		return ReconcileResult::NOT_APPLIED;
	}

	/**
	 * Set the final status of the batch.
	 *
	 * @param Job   $job     Job.
	 * @param array $summary Job summary.
	 * @return void
	 */
	public function finish( Job $job, array $summary ): void {
		$batch = $this->ledger->batch( (int) ( $job->params['batch_id'] ?? 0 ) );
		if ( ! $batch || 'rolling_back' !== $batch->status ) {
			return;
		}
		$to = $this->ledger->refreshBatchStatus( $batch, array( 'rolling_back' ) );
		if ( '' === $to ) {
			return; // Set meanwhile, or the update failed: LedgerService::finishStuckRollbacks() sets it later.
		}
		Logger::log(
			'rolled_back' === $to ? Logger::INFO : Logger::WARNING,
			'ledger.rollback_finished',
			array(
				'object_type' => 'ledger_batch',
				'object_id'   => (string) $batch->id,
				'job_id'      => $job->id,
				'context'     => array(
					'status' => $to,
					'job'    => $summary['status'],
				),
			)
		);
	}
}
