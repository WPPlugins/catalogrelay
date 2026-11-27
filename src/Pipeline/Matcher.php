<?php
/**
 * ID, SKU, GTIN matching (P09-FR-006).
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Pipeline;

/**
 * Rules run in the order ID, SKU, global unique ID. Keys that point to different products are an error (nothing is
 * overwritten); an ID that matches nothing is an error unless the SKU or GTIN finds the product.
 */
final class Matcher {

	/**
	 * Strategies in order.
	 *
	 * @var MatchStrategy[]
	 */
	private $strategies;

	/**
	 * Constructor.
	 *
	 * @param MatchStrategy[]|null $strategies Strategies (default: id, sku, gtin).
	 */
	public function __construct( ?array $strategies = null ) {
		$this->strategies = null === $strategies ? array( new IdStrategy(), new SkuStrategy(), new GtinStrategy() ) : $strategies;
	}

	/**
	 * Match a row.
	 *
	 * @param RowContext $r Row.
	 * @return MatchResult
	 */
	public function match( RowContext $r ): MatchResult {
		$found = array();
		foreach ( $this->strategies as $s ) {
			$found[ $s->key() ] = $s->find( $r );
		}
		$res = new MatchResult();
		$id  = $found['id'] ?? 0;
		$sku = $found['sku'] ?? 0;
		$gt  = $found['gtin'] ?? 0;
		if ( $id && $sku && $id !== $sku ) {
			$res->error = 'sku_conflict';
			return $res;
		}
		if ( $id ) {
			$res->id  = $id;
			$res->via = 'id';
		} elseif ( $sku ) {
			$res->id  = $sku;
			$res->via = 'sku';
		}
		if ( $res->id && $gt && $gt !== $res->id ) {
			$res->error = 'gtin_conflict';
			return $res;
		}
		if ( ! $res->id && $gt ) {
			$res->id  = $gt;
			$res->via = 'gtin';
		}
		if ( ! $res->id && $r->id() > 0 ) {
			$res->error = 'id_not_found';
		}
		return $res;
	}
}
