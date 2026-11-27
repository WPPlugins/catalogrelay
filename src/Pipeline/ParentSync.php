<?php
/**
 * Variable product price/stock synchronisation, batched (P09-FR-007 AC5, FR-013).
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Pipeline;

/**
 * Variations that were written mark their parent dirty; the parent is recalculated once when the next row belongs to another
 * parent, at the end of the job and at shutdown, instead of once per variation.
 */
final class ParentSync {

	/**
	 * Dirty parents.
	 *
	 * @var array<int,bool>
	 */
	private static $dirty = array();

	/**
	 * Mark a parent.
	 *
	 * @param int $parent Parent id.
	 * @return void
	 */
	public static function mark( int $parent ): void {
		if ( $parent > 0 ) {
			self::$dirty[ $parent ] = true;
		}
	}

	/**
	 * Recalculate every dirty parent except one (the parent of the row being processed).
	 *
	 * @param int $except Parent id to keep dirty.
	 * @return void
	 */
	public static function flush( int $except = 0 ): void {
		foreach ( array_keys( self::$dirty ) as $parent ) {
			if ( $parent === $except ) {
				continue;
			}
			unset( self::$dirty[ $parent ] );
			self::syncNow( $parent );
		}
	}

	/**
	 * Recalculate one parent now.
	 *
	 * @param int $parent Parent id.
	 * @return void
	 */
	public static function syncNow( int $parent ): void {
		global $wc_deferred_product_sync;
		unset( self::$dirty[ $parent ] );
		if ( class_exists( 'WC_Product_Variable' ) ) {
			wp_cache_delete( $parent, 'post_meta' );
			\WC_Product_Variable::sync( $parent );
			// Every variation save also queued the parent for WooCommerce's own sync at shutdown: the same work again. A
			// variation saved after this sync queues it anew.
			if ( ! empty( $wc_deferred_product_sync ) && is_array( $wc_deferred_product_sync ) ) {
				$wc_deferred_product_sync = array_values( array_diff( wp_parse_id_list( $wc_deferred_product_sync ), array( $parent ) ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited,WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WooCommerce's own queue, only this parent is taken out.
			}
		}
	}

	/**
	 * Whether parents are waiting.
	 *
	 * @return bool
	 */
	public static function pending(): bool {
		return (bool) self::$dirty;
	}

	/**
	 * Forget (tests).
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$dirty = array();
	}
}
