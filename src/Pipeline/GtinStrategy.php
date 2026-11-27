<?php
/**
 * Match by global unique ID (GTIN, UPC, EAN, ISBN).
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Pipeline;

/**
 * Uses WooCommerce's own lookup (WooCommerce 10.0, the minimum, has it). The value is reduced to the stored form first.
 */
final class GtinStrategy implements MatchStrategy {

	/**
	 * Key.
	 *
	 * @return string
	 */
	public function key(): string {
		return 'gtin';
	}

	/**
	 * Find.
	 *
	 * @param RowContext $r Row.
	 * @return int
	 */
	public function find( RowContext $r ): int {
		$gtin = (string) preg_replace( '/[^0-9Xx\-]/', '', $r->text( 'global_unique_id' ) );
		return '' === $gtin ? 0 : (int) wc_get_product_id_by_global_unique_id( $gtin );
	}
}
