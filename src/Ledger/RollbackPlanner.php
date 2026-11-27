<?php
/**
 * Conflict-aware rollback preview (P09-FR-012).
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Ledger;

use Rotosix\CatalogRelay\Job\JobParams;
use Rotosix\CatalogRelay\Job\JobRowsRepo;
use Rotosix\CatalogRelay\Pipeline\Fresh;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\Chunk;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\ItemRef;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\ItemResult;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\Job;
use Rotosix\CatalogRelay\Vendor\Core\Ledger\AdapterRegistry;
use Rotosix\CatalogRelay\Vendor\Core\Ledger\LedgerService;
use Rotosix\CatalogRelay\Vendor\Core\Ledger\SnapshotCodec;
use Rotosix\CatalogRelay\Vendor\Core\Loader\Container;

/**
 * Applies exactly the rule the core rollback applies (restore when the current fingerprint equals the one recorded after the
 * write, conflict otherwise), but only reads: the verdict of every ledger row is stored in job_rows. Statuses used:
 * "changed" (will be restored, code "restore"), "conflict" (price_changed, status_changed, modified_after_import, has_orders),
 * "skipped" (unchanged, gone, done_already). Row number = ledger row id. Only the rows a rollback looks at are judged, and
 * a row is judged against the object as the rollback of the later batches of the chain leaves it (newest batch first).
 */
final class RollbackPlanner {

	/**
	 * Ledger rows after the cursor.
	 *
	 * @param Job   $job    Job.
	 * @param array $cursor Cursor {after, total}.
	 * @param int   $size   Rows per chunk.
	 * @return Chunk
	 */
	public static function nextChunk( Job $job, array $cursor, int $size ): Chunk {
		global $wpdb;
		$batches = array_values( array_filter( array_map( 'intval', (array) ( $job->params['batches'] ?? array() ) ) ) );
		if ( ! $batches ) {
			return new Chunk( array(), array( 'after' => 0 ), true, 0 );
		}
		$in     = implode( ', ', array_fill( 0, count( $batches ), '%d' ) );
		$states = array_merge( LedgerService::RETRY_STATES, LedgerService::KEEP_STATES ); // What the rollback restores or has done.
		$sin    = implode( ', ', array_fill( 0, count( $states ), '%s' ) );
		$table  = $wpdb->prefix . 'catalogrelay_ledger';
		$after  = (int) ( $cursor['after'] ?? 0 );
		$total  = isset( $cursor['total'] ) ? (int) $cursor['total'] : (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE batch_id IN ($in) AND state IN ($sin)", array_merge( array( $table ), $batches, $states ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders generated from a list.
		$ids    = (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE batch_id IN ($in) AND state IN ($sin) AND id > %d ORDER BY id LIMIT %d", array_merge( array( $table ), $batches, $states, array( $after, $size ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders generated from a list.
		$items  = array();
		foreach ( $ids as $id ) {
			$items[] = new ItemRef( 'l' . $id, array( 'ledger' => (int) $id ) );
			$after   = (int) $id;
		}
		return new Chunk(
			$items,
			array(
				'after' => $after,
				'total' => $total,
			),
			count( $ids ) < $size,
			$total
		);
	}

	/**
	 * Classify one ledger row.
	 *
	 * @param Job     $job  Job.
	 * @param ItemRef $item Item.
	 * @return ItemResult
	 */
	public static function process( Job $job, ItemRef $item ): ItemResult {
		global $wpdb;
		$d   = Container::requireCurrent();
		$id  = (int) $item->payload['ledger'];
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $wpdb->prefix . 'catalogrelay_ledger', $id ), ARRAY_A );
		if ( ! $row ) {
			return ItemResult::skipped( 'gone' );
		}
		$ref = (string) $row['object_ref'];
		$pid = (int) $ref;
		if ( in_array( $row['state'], LedgerService::KEEP_STATES, true ) ) {
			JobRowsRepo::record( $job->id, $id, 0, 'skipped', 'done_already', $row['adapter'], $pid, (string) $row['adapter'] );
			return ItemResult::skipped( 'done_already' );
		}
		$adapter = AdapterRegistry::get( $d, (string) $row['adapter'] );
		if ( ! $adapter ) {
			JobRowsRepo::record( $job->id, $id, 0, 'conflict', 'modified_after_import', 'adapter', $pid, (string) $row['adapter'] );
			return ItemResult::skipped( 'adapter_missing' );
		}
		$current = $adapter->fingerprint( $ref );
		$snap    = SnapshotCodec::decode( null === $row['snapshot'] ? null : (string) $row['snapshot'], (int) $row['snap_enc'] );
		$field   = (string) $row['adapter'];
		$prod    = false; // Loaded once, when a step needs it.
		$later   = self::afterLaterBatches( $job, $row, null === $current ? '' : $current, $prod );
		switch ( self::verdict( $later['fp'], $row ) ) {
			case 'none':
				JobRowsRepo::record( $job->id, $id, 0, 'skipped', 'unchanged', '', $pid, $field );
				return ItemResult::skipped( 'unchanged' );
			case 'gone':
				JobRowsRepo::record( $job->id, $id, 0, 'skipped', 'gone', '', $pid, $field );
				return ItemResult::skipped( 'gone' );
			case 'restore':
				return self::restorable( $job, $id, $pid, $row, $snap, $later['qty'], self::product( $pid, $prod ) );
		}
		if ( CreatedAdapter::ID === $row['adapter'] ) {
			$code = OrderRefChecker::referenced( $pid ) ? 'has_orders' : 'modified_after_import';
		} elseif ( PriceAdapter::ID === $row['adapter'] ) {
			$code = 'price_changed';
		} elseif ( StatusAdapter::ID === $row['adapter'] ) {
			$code = 'status_changed';
		} else {
			$code = 'modified_after_import';
		}
		JobRowsRepo::record( $job->id, $id, 0, 'conflict', $code, '', $pid, $field, (string) wp_json_encode( self::describe( $row, $snap, null, self::product( $pid, $prod ) ) ) );
		return ItemResult::skipped( 'conflict', $code );
	}

	/**
	 * The product of a ledger row, read from the database the first time a step of process() needs it.
	 *
	 * @param int                   $pid  Product id.
	 * @param \WC_Product|null|false $prod Loaded product (false: not loaded yet).
	 * @param-out \WC_Product|null $prod
	 * @return \WC_Product|null
	 */
	private static function product( int $pid, &$prod ): ?\WC_Product {
		if ( false === $prod ) {
			$prod = Fresh::product( $pid );
		}
		return $prod;
	}

	/**
	 * What the rollback does with a row (RollbackJob::processItem()).
	 *
	 * @param string $cur Fingerprint of the object when the rollback reaches the row ('' = it does not exist).
	 * @param array  $row Ledger row.
	 * @return string none (nothing to restore)|gone|restore|conflict
	 */
	private static function verdict( string $cur, array $row ): string {
		$post    = $row['post_fp'];
		$snap_fp = (string) $row['snapshot_fp'];
		if ( $cur === $snap_fp && ( null === $post || (string) $post === $snap_fp ) ) {
			return 'none';
		}
		if ( '' === $cur && '' !== (string) $post ) {
			return 'gone';
		}
		return null !== $post && $cur === (string) $post ? 'restore' : 'conflict';
	}

	/**
	 * The object as the rollback reaches this row: the batches of the chain are rolled back newest first, so the rows of
	 * the same object in later batches are restored before it (when they are restorable themselves).
	 *
	 * @param Job                   $job  Job.
	 * @param array                 $row  Ledger row.
	 * @param string                $cur  Current fingerprint ('' = the object does not exist).
	 * @param \WC_Product|null|false $prod Product (false: not loaded yet; see product()).
	 * @return array {fp: string, qty: int|null (stock quantity then; null = as it is now)}
	 */
	private static function afterLaterBatches( Job $job, array $row, string $cur, &$prod ): array {
		global $wpdb;
		$out     = array(
			'fp'  => $cur,
			'qty' => null,
		);
		$batches = array_values( array_filter( array_map( 'intval', (array) ( $job->params['batches'] ?? array() ) ) ) );
		$pos     = array_search( (int) $row['batch_id'], $batches, true );
		$later   = false === $pos ? array() : array_slice( $batches, $pos + 1 );
		if ( ! $later ) {
			return $out;
		}
		$in   = implode( ', ', array_fill( 0, count( $later ), '%d' ) );
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT batch_id, state, snapshot, snap_enc, snapshot_fp, post_fp FROM %i WHERE batch_id IN ($in) AND adapter = %s AND object_ref = %s", array_merge( array( $wpdb->prefix . 'catalogrelay_ledger' ), $later, array( (string) $row['adapter'], (string) $row['object_ref'] ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders generated from a list.
		$by   = array_column( $rows, null, 'batch_id' );
		foreach ( array_reverse( $later ) as $b ) {
			$n = $by[ $b ] ?? null;
			if ( ! $n || ! in_array( $n['state'], LedgerService::RETRY_STATES, true ) || 'restore' !== self::verdict( $out['fp'], $n ) ) {
				continue; // Done already, not part of the rollback, nothing to restore, gone or kept as a conflict.
			}
			$out['fp'] = (string) $n['snapshot_fp'];
			$snap      = SnapshotCodec::decode( null === $n['snapshot'] ? null : (string) $n['snapshot'], (int) $n['snap_enc'] );
			if ( StockAdapter::ID === $row['adapter'] && $snap ) {
				$live       = null === $out['qty'] ? self::product( (int) $row['object_ref'], $prod ) : null;
				$out['qty'] = self::stockAfter( $snap, null === $out['qty'] ? ( $live ? (int) $live->get_stock_quantity( 'edit' ) : 0 ) : $out['qty'] );
			}
		}
		return $out;
	}

	/**
	 * Stock quantity after StockAdapter::restore() of a snapshot.
	 *
	 * @param array $snap Snapshot.
	 * @param int   $cur  Quantity before.
	 * @return int
	 */
	private static function stockAfter( array $snap, int $cur ): int {
		$snap_manage  = (bool) ( $snap['manage'] ?? false );
		$after_manage = (bool) ( $snap['after_manage'] ?? $snap_manage );
		if ( ! $snap_manage || ! $after_manage ) {
			return $snap_manage ? (int) ( $snap['qty'] ?? 0 ) : 0;
		}
		$delta = (int) ( $snap['qty'] ?? 0 ) - (int) ( $snap['after_qty'] ?? 0 );
		return $delta >= 0 ? $cur + $delta : $cur - min( -$delta, max( $cur, 0 ) );
	}

	/**
	 * A row that will be restored (or has nothing to restore).
	 *
	 * @param Job              $job  Job.
	 * @param int              $id   Ledger row.
	 * @param int              $pid  Product.
	 * @param array            $row  Row.
	 * @param array|null       $snap Snapshot.
	 * @param int|null         $base Stock quantity when the rollback reaches the row (null: as it is now).
	 * @param \WC_Product|null $prod Product (null: gone).
	 * @return ItemResult
	 */
	private static function restorable( Job $job, int $id, int $pid, array $row, ?array $snap, ?int $base, ?\WC_Product $prod ): ItemResult {
		$field   = (string) $row['adapter'];
		$clamped = false;
		$expect  = self::expected( $row, $snap, $clamped, $base, $prod );
		$desc    = self::describe( $row, $snap, $expect, $prod );
		if ( ! empty( $desc['same'] ) ) {
			JobRowsRepo::record( $job->id, $id, 0, 'skipped', 'unchanged', '', $pid, $field );
			return ItemResult::skipped( 'unchanged' );
		}
		JobRowsRepo::record( $job->id, $id, 0, 'changed', 'restore', '', $pid, $field, (string) wp_json_encode( $desc ) );
		if ( $clamped ) {
			JobRowsRepo::record( $job->id, $id, 0, 'warning', 'clamped_zero', '', $pid, $field );
		}
		return ItemResult::done( 'r:' . $pid );
	}

	/**
	 * Expected value after the restore (stock: current + delta, clamped at zero).
	 *
	 * @param array            $row     Row.
	 * @param array|null       $snap    Snapshot.
	 * @param bool             $clamped Receives whether the result was clamped.
	 * @param int|null         $base    Stock quantity when the rollback reaches the row (null: as it is now).
	 * @param \WC_Product|null $prod    Product (null: gone).
	 * @return array|null
	 */
	private static function expected( array $row, ?array $snap, bool &$clamped, ?int $base, ?\WC_Product $prod ): ?array {
		if ( StockAdapter::ID !== $row['adapter'] || ! $snap ) {
			return null;
		}
		if ( ! $prod ) {
			return null;
		}
		$snap_manage  = (bool) ( $snap['manage'] ?? false );
		$after_manage = (bool) ( $snap['after_manage'] ?? $snap_manage );
		if ( $snap_manage && $after_manage ) {
			$cur   = null === $base ? (int) $prod->get_stock_quantity( 'edit' ) : $base;
			$delta = (int) ( $snap['qty'] ?? 0 ) - (int) ( $snap['after_qty'] ?? 0 );
			$new   = $cur + $delta;
			if ( $new < 0 ) {
				$clamped = true;
				$new     = 0;
			}
			return array(
				'cur' => $cur,
				'new' => $new,
			);
		}
		return array(
			'cur' => null === $base ? (int) $prod->get_stock_quantity( 'edit' ) : $base,
			'new' => $snap_manage ? (int) ( $snap['qty'] ?? 0 ) : null,
		);
	}

	/**
	 * Values for the preview table.
	 *
	 * @param array            $row    Ledger row.
	 * @param array|null       $snap   Snapshot.
	 * @param array|null       $expect Expected stock values.
	 * @param \WC_Product|null $prod   Product (null: gone).
	 * @return array {cur, snapshot, imported?, same?}: raw values (price {reg, sale}, post status slug, stock quantity,
	 *               created product active|trash) that the admin app labels in the user's language.
	 */
	private static function describe( array $row, ?array $snap, ?array $expect, ?\WC_Product $prod ): array {
		$out = array(
			'cur'      => '',
			'snapshot' => '',
		);
		if ( ! $prod ) {
			return $out;
		}
		switch ( $row['adapter'] ) {
			case PriceAdapter::ID:
				$cur             = PriceAdapter::fields( $prod );
				$snapf           = array(
					'reg'  => ProductSnapshot::dec( (string) ( $snap['reg'] ?? '' ) ),
					'sale' => ProductSnapshot::dec( (string) ( $snap['sale'] ?? '' ) ),
				);
				$out['cur']      = $cur; // {reg, sale}: the admin app labels and formats them.
				$out['snapshot'] = $snapf;
				$out['same']     = $cur === $snapf;
				break;
			case StatusAdapter::ID:
				$out['cur']      = (string) $prod->get_status( 'edit' );
				$out['snapshot'] = (string) ( $snap['status'] ?? '' );
				$out['same']     = $out['cur'] === $out['snapshot'];
				break;
			case StockAdapter::ID:
				$out['cur']      = (string) (int) $prod->get_stock_quantity( 'edit' );
				$out['snapshot'] = (string) ( $snap['qty'] ?? '' );
				$out['imported'] = (string) ( $snap['after_qty'] ?? '' ); // Also for a conflict (the conflict list shows it).
				if ( $expect ) {
					$backorders = (string) ( $snap['backorders'] ?? '' );
					$out['to']  = (string) ( $expect['new'] ?? '' );
					// The restore also puts stock management and the backorders setting back.
					$out['same'] = $expect['cur'] === $expect['new'] && (bool) ( $snap['manage'] ?? false ) === (bool) $prod->get_manage_stock( 'edit' ) && ( '' === $backorders || (string) $prod->get_backorders( 'edit' ) === $backorders );
				}
				break;
			default:
				$out['cur']      = 'active';
				$out['snapshot'] = 'trash';
		}
		return $out;
	}

	/**
	 * Totals of a finished preview.
	 *
	 * @param int   $jobId   Job.
	 * @param array $summary Summary.
	 * @return array
	 */
	public static function totals( int $jobId, array $summary ): array {
		global $wpdb;
		$counts  = JobRowsRepo::counts( $jobId );
		$skipped = JobRowsRepo::codeCounts( $jobId, 'skipped' );
		$deleted = 0;
		if ( defined( 'EMPTY_TRASH_DAYS' ) && ! EMPTY_TRASH_DAYS ) {
			// The site has no trash: WordPress deletes for good what the rollback would move there (the created products).
			$deleted = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE job_id = %d AND status = 'changed' AND fields = %s", $wpdb->prefix . 'catalogrelay_job_rows', $jobId, CreatedAdapter::ID ) );
		}
		return array(
			'rows'      => (int) ( $summary['total'] ?? 0 ),
			'restore'   => (int) ( $counts['changed'] ?? 0 ),
			'conflict'  => (int) ( $counts['conflict'] ?? 0 ),
			'unchanged' => (int) ( $skipped['unchanged'] ?? 0 ) + (int) ( $skipped['done_already'] ?? 0 ),
			'gone'      => (int) ( $skipped['gone'] ?? 0 ),
			'clamped'   => (int) ( $counts['warning'] ?? 0 ),
			'conflicts' => JobRowsRepo::codeCounts( $jobId, 'conflict' ),
			'deleted'   => $deleted,
		);
	}
}
