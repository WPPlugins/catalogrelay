<?php
/**
 * Job type contract.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Jobs;

/**
 * A product registers one implementation per job type with JobEngine::registerType().
 */
interface JobTypeInterface {

	/**
	 * Type id, e.g. "catalogrelay.import".
	 *
	 * @return string
	 */
	public function type(): string;

	/**
	 * Current cursor format version.
	 *
	 * @return int
	 */
	public function cursorVersion(): int;

	/**
	 * Convert a stored cursor of an older version; null means "not understood" (job becomes needs_manual).
	 *
	 * @param int   $fromVersion Stored version.
	 * @param array $data        Stored cursor data.
	 * @return array|null
	 */
	public function migrateCursor( int $fromVersion, array $data ): ?array;

	/**
	 * Exclusive group for the given params; empty string means "not exclusive".
	 *
	 * @param array $params Job params.
	 * @return string
	 */
	public function exclusiveGroup( array $params ): string;

	/**
	 * Options: budget_s (8), max_retries (3), backoff_s ([60,300,900]), max_chunk (100).
	 *
	 * @return array
	 */
	public function options(): array;

	/**
	 * Read-only: the next chunk after the cursor. Must be deterministic for the same cursor (chunks are replayed).
	 *
	 * @param Job   $job      Job.
	 * @param array $cursor   Decoded cursor data.
	 * @param int   $maxItems Suggested maximum number of items.
	 * @return Chunk
	 */
	public function nextChunk( Job $job, array $cursor, int $maxItems ): Chunk;

	/**
	 * Process one item. Must be safe to re-enter for the same item.
	 *
	 * @param Job     $job  Job.
	 * @param ItemRef $item Item.
	 * @return ItemResult
	 */
	public function processItem( Job $job, ItemRef $item ): ItemResult;

	/**
	 * Decide whether an item that was started but never marked finished took effect.
	 *
	 * @param Job     $job  Job.
	 * @param ItemRef $item Item.
	 * @return int ReconcileResult::APPLIED|NOT_APPLIED|INDETERMINATE.
	 */
	public function reconcile( Job $job, ItemRef $item ): int;

	/**
	 * Called once after the job reached a terminal state.
	 *
	 * @param Job   $job     Job (fresh row).
	 * @param array $summary status, total, processed, failed, skipped.
	 * @return void
	 */
	public function finish( Job $job, array $summary ): void;
}
