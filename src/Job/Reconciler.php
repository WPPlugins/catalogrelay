<?php
/**
 * Decides whether an interrupted row took effect (P09-FR-003 AC4, NFR-013, design 5.3).
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Job;

use Rotosix\CatalogRelay\Images\ImageQueue;
use Rotosix\CatalogRelay\Ledger\PriceAdapter;
use Rotosix\CatalogRelay\Ledger\StatusAdapter;
use Rotosix\CatalogRelay\Ledger\StockAdapter;
use Rotosix\CatalogRelay\Pipeline\Fresh;
use Rotosix\CatalogRelay\Pipeline\Matcher;
use Rotosix\CatalogRelay\Pipeline\ParentSync;
use Rotosix\CatalogRelay\Pipeline\ProductWriter;
use Rotosix\CatalogRelay\Pipeline\RowContext;
use Rotosix\CatalogRelay\Pipeline\RowKey;
use Rotosix\CatalogRelay\Pipeline\RowPlan;
use Rotosix\CatalogRelay\Pipeline\RowPlanner;
use Rotosix\CatalogRelay\Pipeline\ScanState;
use Rotosix\CatalogRelay\Pipeline\Tx;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\ReconcileResult;
use Rotosix\CatalogRelay\Vendor\Core\Ledger\Ledger;
use Rotosix\CatalogRelay\Vendor\Core\Ledger\SnapshotCodec;
use Rotosix\CatalogRelay\Vendor\Core\Loader\Container;
use Rotosix\CatalogRelay\Vendor\Core\Log\Logger;

/**
 * The job engine marks a row "started" before the write and "done" after it; a process that dies in between leaves a started
 * row. This class looks at the shop and the ledger to find out which side of the write the process died on.
 *
 *  - created product: the row key found with the product means it was created (the product and its key are written in one
 *    transaction); not found means nothing happened.
 *  - updated product: every snapshot of the row that is still "captured" is compared with the live value. All groups already
 *    differ from their snapshot: applied (a value that is neither the snapshot nor the target was changed by somebody else
 *    in the meantime and is kept, with a warning). No group differs: not applied. Partly: not applied (the retry is
 *    idempotent because the snapshots are never taken twice).
 */
final class Reconciler {

	/**
	 * Decide.
	 *
	 * @param JobParams  $p    Params.
	 * @param RowContext $c    Row.
	 * @param ScanState  $scan Scan.
	 * @param int        $jobId Job.
	 * @return int ReconcileResult constant.
	 */
	public static function decide( JobParams $p, RowContext $c, ScanState $scan, int $jobId ): int {
		$key = RowKey::find( $c->rowKey, $p->rootStarted() );
		if ( $key > 0 ) {
			ProductWriter::registerCreated( $p, $key ); // A create that was not atomic may lack its ledger registration.
			self::requeueImages( $jobId, $c, $key, $p, true );
			return ReconcileResult::APPLIED;
		}
		$m = ( new Matcher() )->match( $c );
		if ( '' !== $m->error || 0 === $m->id ) {
			// Nothing to update and no created product: a create that died before the commit leaves nothing behind.
			if ( ! Tx::available() && '' === $c->sku() && 0 === $c->id() ) {
				return ReconcileResult::INDETERMINATE;
			}
			return ReconcileResult::NOT_APPLIED;
		}
		$captured = self::capturedRows( $p->batchId(), $m->id );
		$plan     = ( new RowPlanner() )->plan( $c, $p, $scan, false );
		if ( ! $captured ) {
			if ( RowPlan::UNCHANGED !== $plan->kind ) {
				return ReconcileResult::NOT_APPLIED;
			}
			// Unchanged: the images are in place, but the process may have died before the parent of a variation was synchronised.
			if ( $plan->product && $plan->product->is_type( 'variation' ) ) {
				ParentSync::mark( (int) $plan->product->get_parent_id() );
			}
			return ReconcileResult::APPLIED;
		}
		$applied = 0;
		foreach ( $captured as $row ) {
			if ( self::groupApplied( $row, $m->id ) ) {
				++$applied;
			}
		}
		if ( count( $captured ) !== $applied ) {
			return ReconcileResult::NOT_APPLIED;
		}
		self::finalizeRows( $p->batchId(), $m->id, $captured );
		if ( $plan->set || $plan->changes ) {
			Logger::log(
				Logger::WARNING,
				'import.changed_during_resume',
				array(
					'object_type' => 'product',
					'object_id'   => (string) $m->id,
					'job_id'      => $jobId,
				)
			);
			JobRowsRepo::record( $jobId, $c->row, $c->offset, 'warning', 'changed_during_resume', '', $m->id );
		}
		// The process may have died before the row's images were queued (they are queued after the write).
		self::requeueImages( $jobId, $c, $m->id, $p, false );
		return ReconcileResult::APPLIED;
	}

	/**
	 * Ledger rows of this product still waiting for their post-write state.
	 *
	 * @param int $batchId Batch.
	 * @param int $id      Product.
	 * @return array[] id, adapter, snapshot, snap_enc.
	 */
	private static function capturedRows( int $batchId, int $id ): array {
		global $wpdb;
		if ( $batchId < 1 ) {
			return array();
		}
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, adapter, snapshot, snap_enc FROM {$wpdb->prefix}catalogrelay_ledger WHERE batch_id = %d AND object_ref = %s AND state = 'captured' AND adapter IN (%s, %s, %s)", $batchId, (string) $id, PriceAdapter::ID, StockAdapter::ID, StatusAdapter::ID ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from the prefix.
	}

	/**
	 * Whether the live product differs from the snapshot in the declared fields of the group.
	 *
	 * @param array $row Ledger row.
	 * @param int   $id  Product.
	 * @return bool
	 */
	private static function groupApplied( array $row, int $id ): bool {
		$snap = SnapshotCodec::decode( null === $row['snapshot'] ? null : (string) $row['snapshot'], (int) $row['snap_enc'] );
		$prod = Fresh::product( $id );
		if ( ! $prod || ! $snap ) {
			return false;
		}
		switch ( $row['adapter'] ) {
			case PriceAdapter::ID:
				return PriceAdapter::fields( $prod ) !== array(
					'reg'  => \Rotosix\CatalogRelay\Ledger\ProductSnapshot::dec( (string) ( $snap['reg'] ?? '' ) ),
					'sale' => \Rotosix\CatalogRelay\Ledger\ProductSnapshot::dec( (string) ( $snap['sale'] ?? '' ) ),
				);
			case StatusAdapter::ID:
				return (string) $prod->get_status( 'edit' ) !== (string) ( $snap['status'] ?? '' );
			case StockAdapter::ID:
				$qty = $prod->get_stock_quantity( 'edit' );
				return (bool) $prod->get_manage_stock( 'edit' ) !== (bool) ( $snap['manage'] ?? false )
					|| ( null === $qty ? null : (int) $qty ) !== ( isset( $snap['qty'] ) ? (int) $snap['qty'] : null )
					|| (string) $prod->get_stock_status( 'edit' ) !== (string) ( $snap['status'] ?? '' );
		}
		return false;
	}

	/**
	 * Record "written" and the post-write fingerprint for rows whose write did happen.
	 *
	 * @param int     $batchId  Batch.
	 * @param int     $id       Product.
	 * @param array[] $captured Rows.
	 * @return void
	 */
	private static function finalizeRows( int $batchId, int $id, array $captured ): void {
		$batch = Ledger::batchFor( Container::requireCurrent(), $batchId );
		if ( ! $batch ) {
			return;
		}
		foreach ( $captured as $row ) {
			// guardedWrite() on a "captured" row keeps the snapshot and only records the post-write fingerprint.
			Ledger::guardedWrite( $batch, (string) $row['adapter'], (string) $id, '__return_null' );
		}
	}

	/**
	 * A written row was recognised: the image downloads may not have been queued before the process died.
	 *
	 * @param int        $jobId Job.
	 * @param RowContext $c     Row.
	 * @param int        $id    Product.
	 * @param JobParams  $p     Params.
	 * @param bool       $created The row created the product: "only update fields" does not apply to a create.
	 * @return void
	 */
	private static function requeueImages( int $jobId, RowContext $c, int $id, JobParams $p, bool $created ): void {
		$images = $c->text( 'images' );
		if ( '' !== $images ) {
			$only = $created ? array() : (array) $p->option( 'only_fields', array() );
			if ( ! $only || in_array( 'images', $only, true ) ) {
				ImageQueue::enqueueAt( $p->retryOf() > 0 ? $p->retryOf() : $jobId, $c->row, $c->offset, $id, \Rotosix\CatalogRelay\Pipeline\RowParser::splitList( $images ) );
			}
		}
		$prod = Fresh::product( $id );
		if ( $prod && $prod->is_type( 'variation' ) ) {
			ParentSync::mark( (int) $prod->get_parent_id() );
		}
	}
}
