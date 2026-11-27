<?php
/**
 * Match by SKU.
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Pipeline;

/**
 * Uses the WooCommerce lookup, which ignores trashed products.
 */
final class SkuStrategy implements MatchStrategy {

	/**
	 * Key.
	 *
	 * @return string
	 */
	public function key(): string {
		return 'sku';
	}

	/**
	 * Find.
	 *
	 * @param RowContext $r Row.
	 * @return int
	 */
	public function find( RowContext $r ): int {
		$sku = $r->sku();
		return '' === $sku ? 0 : (int) wc_get_product_id_by_sku( $sku );
	}
}
