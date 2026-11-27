<?php
/**
 * Job type catalogrelay.retry: only the failed rows of an earlier job (P09-FR-004).
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Job;

use Rotosix\CatalogRelay\Files\CsvReader;
use Rotosix\CatalogRelay\Files\FileStore;
use Rotosix\CatalogRelay\Pipeline\BulkMode;
use Rotosix\CatalogRelay\Pipeline\ProductWriter;
use Rotosix\CatalogRelay\Pipeline\RowParser;
use Rotosix\CatalogRelay\Pipeline\RowPlanner;
use Rotosix\CatalogRelay\Pipeline\RowResult;
use Rotosix\CatalogRelay\Pipeline\ScanBuilder;
use Rotosix\CatalogRelay\Pipeline\ScanState;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\Chunk;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\ItemRef;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\ItemResult;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\Job;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\ReconcileResult;
use Rotosix\CatalogRelay\Vendor\Core\Ledger\Ledger;

/**
 * Cursor {after: last failed row number handled}. The failed rows live under the root job; a row that works now is marked
 * "resolved" there, a row that still fails keeps its place with the new message, and a row that is now skipped (nothing to
 * update, or already there) is resolved and listed as skipped on both jobs, as an import lists it. No other row of the file
 * is read or written.
 */
final class RetryJobType extends AbstractFileJob {

	const TYPE = 'catalogrelay.retry';

	/**
	 * Failure codes of rows the job engine gave up on (a Throwable after the commit, crashes, an undecided reconcile, memory
	 * or unreadable retry data on a row whose earlier attempt may have died mid-write): such a row may have created its
	 * product.
	 */
	const ENGINE_CODES = array( 'exception', 'crashed_repeatedly', 'reconcile_uncertain', 'memory', 'payload_lost' );

	/**
	 * Type id.
	 *
	 * @return string
	 */
	public function type(): string {
		return self::TYPE;
	}

	/**
	 * Same group as imports.
	 *
	 * @param array $params Params.
	 * @return string
	 */
	public function exclusiveGroup( array $params ): string {
		return ImportJobType::GROUP;
	}

	/**
	 * Codes a retry handles unless the caller lists others (rows that are "not supported yet" stay out by default).
	 *
	 * @param JobParams $p Params.
	 * @return string[]
	 */
	public static function codes( JobParams $p ): array {
		return array_values( array_filter( (array) ( $p->data['include_codes'] ?? array() ) ) );
	}

	/**
	 * Next failed rows of the root job.
	 *
	 * @param Job   $job      Job.
	 * @param array $cursor   Cursor.
	 * @param int   $maxItems Engine suggestion.
	 * @return Chunk
	 * @throws \RuntimeException When the file is gone.
	 */
	public function nextChunk( Job $job, array $cursor, int $maxItems ): Chunk {
		$p = JobParams::of( $job );
		if ( ! FileStore::hasSource( $p->ref() ) ) {
			throw new \RuntimeException( 'The import file no longer exists.' );
		}
		$after = (int) ( $cursor['after'] ?? 0 );
		if ( ! ScanBuilder::ready( $p ) ) {
			// The file-level rules (repeated SKU or GTIN) need the scan, which a newer format or a damaged file makes again.
			ScanBuilder::advance( $p, 4.0 );
			return new Chunk( array(), array( 'after' => $after ), false, (int) ( $p->data['failed_total'] ?? 0 ) );
		}
		$size   = ChunkTuner::next( $job->id, $maxItems );
		$reader = new CsvReader( $p->path(), $p->delimiter() );
		$rows   = JobRowsRepo::failed( $p->retryOf(), $after, $size, self::codes( $p ) );
		$items  = array();
		foreach ( $rows as $r ) {
			$cells = $reader->at( (int) $r['byte_offset'] );
			$after = (int) $r['row_no'];
			if ( null === $cells ) {
				continue;
			}
			$items[] = new ItemRef(
				'r' . $r['row_no'],
				array(
					'row'   => (int) $r['row_no'],
					'off'   => (int) $r['byte_offset'],
					'cells' => $cells,
					'code'  => (string) $r['code'],
				)
			);
		}
		$done = count( $rows ) < $size;
		return new Chunk( $items, array( 'after' => $after ), $done, (int) ( $p->data['failed_total'] ?? 0 ) );
	}

	/**
	 * Process one failed row again.
	 *
	 * @param Job     $job  Job.
	 * @param ItemRef $item Item.
	 * @return ItemResult
	 */
	public function processItem( Job $job, ItemRef $item ): ItemResult {
		$t0 = microtime( true );
		BulkMode::enter();
		$p           = JobParams::of( $job );
		$ctx         = RowParser::parse( (array) $item->payload['cells'], (int) $item->payload['row'], (int) $item->payload['off'], $p );
		$again       = self::isReplay( $job->id, $item->key );
		$ctx->replay = $again || in_array( (string) ( $item->payload['code'] ?? '' ), self::ENGINE_CODES, true ); // A row the engine gave up on may have created its product.
		if ( $again ) {
			JobRowsRepo::forget( $job->id, $ctx->row ); // The outcome an interrupted attempt recorded is replaced by this one.
		}
		try {
			$plan   = ( new RowPlanner() )->plan( $ctx, $p, ScanState::load( $p ), false );
			$result = ( new ProductWriter() )->apply( $plan, $ctx, $p, $job );
		} catch ( \WC_Data_Exception $e ) {
			$result = RowResult::failed( self::wcCode( $e ), $e->getErrorCode() );
		}
		foreach ( $result->warnings as $w ) {
			JobRowsRepo::record( $p->retryOf(), $ctx->row, $ctx->offset, 'warning', $w->code, $w->detail, $result->productId );
			JobRowsRepo::record( $job->id, $ctx->row, $ctx->offset, 'warning', $w->code, $w->detail, $result->productId ); // The retry's own totals and status.
		}
		if ( RowResult::FAILED === $result->kind ) {
			JobRowsRepo::refail( $p->retryOf(), $ctx->row, $result->code, $result->detail );
			JobRowsRepo::record( $job->id, $ctx->row, $ctx->offset, 'failed', $result->code, $result->detail );
			$out = ItemResult::failed( $result->code, $result->detail );
		} elseif ( RowResult::SKIPPED === $result->kind ) {
			// Nothing was written: no longer a failed row, but listed as skipped (on the import too), not as fixed.
			JobRowsRepo::resolve( $p->retryOf(), $ctx->row, $job->id );
			JobRowsRepo::record( $p->retryOf(), $ctx->row, $ctx->offset, 'skipped', $result->code, $result->detail );
			JobRowsRepo::record( $job->id, $ctx->row, $ctx->offset, 'skipped', $result->code, $result->detail );
			$out = ItemResult::skipped( $result->code, $result->detail );
		} else {
			JobRowsRepo::resolve( $p->retryOf(), $ctx->row, $job->id );
			$out = ItemResult::done( $result->ref() );
		}
		ChunkTuner::observe( $job->id, ( microtime( true ) - $t0 ) * 1000 );
		return $out;
	}

	/**
	 * Same rules as an import. A row found written is fixed: the engine marks it done without processItem(), so it is
	 * resolved on the root job here (a later retry would otherwise take it again as a failed row and create it twice).
	 *
	 * @param Job     $job  Job.
	 * @param ItemRef $item Item.
	 * @return int
	 */
	public function reconcile( Job $job, ItemRef $item ): int {
		$p       = JobParams::of( $job );
		$ctx     = RowParser::parse( (array) $item->payload['cells'], (int) $item->payload['row'], (int) $item->payload['off'], $p );
		$verdict = Reconciler::decide( $p, $ctx, ScanState::load( $p ), $job->id );
		if ( ReconcileResult::APPLIED === $verdict ) {
			JobRowsRepo::resolve( $p->retryOf(), $ctx->row, $job->id );
		}
		return $verdict;
	}

	/**
	 * Totals, ledger batch and a fresh failed-rows CSV of the root job.
	 *
	 * @param Job   $job     Job.
	 * @param array $summary Summary.
	 * @return void
	 */
	public function finish( Job $job, array $summary ): void {
		$p = JobParams::of( $job );
		BulkMode::leave();
		JobRowsRepo::sentinel( $job->id, 'totals', ImportJobType::totals( $job->id, $summary ) );
		if ( $p->batchId() > 0 ) {
			Ledger::commitBatch( $p->batchId() );
		}
		ReportWriter::writeFile( $p->retryOf(), $p );
		ImportJobType::scheduleFinalize( $job->id );
	}
}
