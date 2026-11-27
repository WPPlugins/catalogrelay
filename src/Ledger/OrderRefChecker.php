<?php
/**
 * Which products do orders refer to? (P09-FR-012, design 6.6)
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Ledger;

/**
 * Reads only the order item tables, which are the same for HPOS and for the legacy post storage, so the answer does not
 * depend on the order storage setting and no order object or order table is touched.
 */
final class OrderRefChecker {

	const BATCH = 100;

	/**
	 * Seconds an answer stays valid inside one process: long enough for the rows of one chunk, short enough that an order
	 * placed while a worker keeps running is seen by the next chunk.
	 */
	const TTL = 3;

	/**
	 * Cache: product id => {referenced: bool, at: unix time}.
	 *
	 * @var array<int,array>
	 */
	private static $cache = array();

	/**
	 * Whether any order line refers to the product (as product or variation).
	 *
	 * @param int $id Product id.
	 * @return bool
	 */
	public static function referenced( int $id ): bool {
		if ( ! isset( self::$cache[ $id ] ) || self::$cache[ $id ]['at'] < time() - self::TTL ) {
			self::load( array_merge( array( $id ), self::following( $id ) ) );
		}
		return self::$cache[ $id ]['referenced'] ?? false;
	}

	/**
	 * Fill the cache for a list of products with one query.
	 *
	 * @param int[] $ids Product ids (at most BATCH).
	 * @return void
	 */
	public static function load( array $ids ): void {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		$ids = array_slice( $ids, 0, self::BATCH );
		if ( ! $ids ) {
			return;
		}
		$found = array();
		$in    = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$args  = array_merge( array( $wpdb->prefix . 'woocommerce_order_itemmeta' ), $ids );
		// meta_value is a longtext column holding the id as text; the comparison is done on the numeric ids.
		$rows = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT meta_value FROM %i WHERE meta_key IN ('_product_id', '_variation_id') AND meta_value IN ($in)", $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders generated from a list.
		foreach ( (array) $rows as $v ) {
			$found[ (int) $v ] = true;
		}
		// Answers older than the TTL are never used again: drop them, so a long worker does not keep one per product.
		foreach ( self::$cache as $old => $entry ) {
			if ( $entry['at'] < time() - self::TTL ) {
				unset( self::$cache[ $old ] );
			}
		}
		foreach ( $ids as $id ) {
			self::$cache[ $id ] = array(
				'referenced' => isset( $found[ $id ] ),
				'at'         => time(),
			);
		}
	}

	/**
	 * Created products that follow this one in the same ledger batch: they are asked next during a rollback, so one
	 * query serves up to BATCH products.
	 *
	 * @param int $id Product id.
	 * @return int[]
	 */
	private static function following( int $id ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'catalogrelay_ledger';
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT id, batch_id FROM %i WHERE adapter = %s AND object_ref = %s ORDER BY id DESC LIMIT 1', $table, CreatedAdapter::ID, (string) $id ), ARRAY_A );
		if ( ! $row ) {
			return array();
		}
		$refs = $wpdb->get_col( $wpdb->prepare( "SELECT object_ref FROM %i WHERE batch_id = %d AND adapter = %s AND id > %d AND state IN ('written', 'conflict') ORDER BY id LIMIT %d", $table, (int) $row['batch_id'], CreatedAdapter::ID, (int) $row['id'], self::BATCH - 1 ) );
		return array_map( 'intval', (array) $refs );
	}

	/**
	 * Forget cached answers (an order was placed, tests).
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$cache = array();
	}
}
