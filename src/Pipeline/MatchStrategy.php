<?php
/**
 * Matching rule (P09-FR-006).
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Pipeline;

/**
 * Finds the existing product a row refers to by one key.
 */
interface MatchStrategy {

	/**
	 * Key: id, sku or gtin.
	 *
	 * @return string
	 */
	public function key(): string;

	/**
	 * Product id or 0.
	 *
	 * @param RowContext $r Row.
	 * @return int
	 */
	public function find( RowContext $r ): int;
}
