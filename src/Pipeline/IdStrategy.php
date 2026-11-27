<?php
/**
 * Match by product ID.
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Pipeline;

/**
 * An ID matches products and variations that are not in the trash.
 */
final class IdStrategy implements MatchStrategy {

	/**
	 * Key.
	 *
	 * @return string
	 */
	public function key(): string {
		return 'id';
	}

	/**
	 * Find.
	 *
	 * @param RowContext $r Row.
	 * @return int
	 */
	public function find( RowContext $r ): int {
		$id = $r->id();
		if ( $id < 1 ) {
			return 0;
		}
		wp_cache_delete( $id, 'posts' );
		$post = get_post( $id );
		if ( $post && in_array( $post->post_type, array( 'product', 'product_variation' ), true ) && 'trash' !== $post->post_status ) {
			return $id;
		}
		return 0;
	}
}
