<?php
/**
 * Uncached product loading.
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Pipeline;

/**
 * Bulk mode suspends cache invalidation, so objects are read through caches that were cleared by hand.
 */
final class Fresh {

	/**
	 * Load a product from the database.
	 *
	 * @param int $id Product id.
	 * @return \WC_Product|null
	 */
	public static function product( int $id ): ?\WC_Product {
		if ( $id < 1 ) {
			return null;
		}
		wp_cache_delete( $id, 'post_meta' );
		wp_cache_delete( $id, 'posts' );
		$status = get_post_status( $id );
		if ( false === $status || 'trash' === $status ) {
			return null;
		}
		$p = wc_get_product( $id );
		return $p instanceof \WC_Product ? $p : null;
	}
}
