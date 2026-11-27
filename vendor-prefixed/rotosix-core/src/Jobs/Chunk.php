<?php
/**
 * A chunk of work.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Jobs;

/**
 * Result of JobTypeInterface::nextChunk().
 */
final class Chunk {

	/**
	 * Items.
	 *
	 * @var ItemRef[]
	 */
	public $items;

	/**
	 * Cursor after this chunk (null = keep the current cursor).
	 *
	 * @var array|null
	 */
	public $nextCursor;

	/**
	 * Whether this is the last chunk.
	 *
	 * @var bool
	 */
	public $done;

	/**
	 * Total number of items when known.
	 *
	 * @var int|null
	 */
	public $total;

	/**
	 * Constructor.
	 *
	 * @param ItemRef[]  $items      Items (re-indexed as a list: the engine tells the last item by its position).
	 * @param array|null $nextCursor Next cursor.
	 * @param bool       $done       Last chunk.
	 * @param int|null   $total      Total when known.
	 */
	public function __construct( array $items, ?array $nextCursor, bool $done, ?int $total = null ) {
		$this->items      = array_values( $items );
		$this->nextCursor = $nextCursor;
		$this->done       = $done;
		$this->total      = $total;
	}
}
