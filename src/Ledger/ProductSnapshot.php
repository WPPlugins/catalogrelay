<?php
/**
 * Shared helpers of the product snapshot adapters.
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Ledger;

use Rotosix\CatalogRelay\Pipeline\Fresh;
use Rotosix\CatalogRelay\Pipeline\ParentSync;

/**
 * Product loading that never trusts a cached object, and parent price synchronisation after a variation changed.
 */
final class ProductSnapshot {

	/**
	 * Products read while memoize() is on (null: off).
	 *
	 * @var array<string,\WC_Product|null>|null
	 */
	private static $memo = null;

	/**
	 * Load a live product (not trashed) from the database.
	 *
	 * @param string $ref Product id as a string.
	 * @return \WC_Product|null
	 */
	public static function load( string $ref ): ?\WC_Product {
		if ( null === self::$memo ) {
			return Fresh::product( (int) $ref ); // One rule for every uncached read: the pipeline's.
		}
		if ( ! array_key_exists( $ref, self::$memo ) ) {
			self::$memo[ $ref ] = Fresh::product( (int) $ref );
		}
		return self::$memo[ $ref ];
	}

	/**
	 * Share one read of a product between the ledger groups of one write (ProductWriter::update() only: every snapshot is
	 * taken before the save and every post-write state after it, so one read before and one after suffice). Rollbacks,
	 * previews and reconcile always read the database.
	 *
	 * @param bool $on On (empty memo) or off.
	 * @return void
	 */
	public static function memoize( bool $on ): void {
		self::$memo = $on ? array() : null;
	}

	/**
	 * Drop the shared reads (the product is about to be saved).
	 *
	 * @return void
	 */
	public static function forget(): void {
		if ( null !== self::$memo ) {
			self::$memo = array();
		}
	}

	/**
	 * Normalize a decimal string so "10" and "10.00" compare equal.
	 *
	 * @param string $v Value.
	 * @return string
	 */
	public static function dec( $v ): string {
		$v = trim( (string) $v );
		if ( '' === $v || ! is_numeric( $v ) ) {
			return $v;
		}
		$s = rtrim( rtrim( number_format( (float) $v, 6, '.', '' ), '0' ), '.' );
		return '' === $s ? '0' : $s;
	}

	/**
	 * After a variation was written outside the import pipeline (a rollback), recompute the parent's price range.
	 *
	 * @param \WC_Product $p Product.
	 * @return void
	 */
	public static function syncParent( \WC_Product $p ): void {
		if ( $p->is_type( 'variation' ) && $p->get_parent_id() > 0 ) {
			ParentSync::syncNow( $p->get_parent_id() );
		}
	}
}
