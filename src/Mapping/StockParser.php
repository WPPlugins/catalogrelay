<?php
/**
 * Stock quantity parsing (P09-FR-010).
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Mapping;

/**
 * Accepts whole numbers with the store's separators (a zero fraction such as 5.0 is fine, "1,000" is a thousand when the
 * thousand separator is a comma), rejects text such as "xx", real fractions and separators that only fit swapped.
 */
final class StockParser {

	/**
	 * Parse a stock cell.
	 *
	 * @param string $raw      Cell.
	 * @param string $decimal  Decimal separator of the store or file.
	 * @param string $thousand Thousand separator.
	 * @return FieldValue
	 */
	public static function parse( string $raw, string $decimal = '.', string $thousand = ',' ): FieldValue {
		$t = trim( $raw );
		if ( '' === $t ) {
			return FieldValue::unset();
		}
		if ( '[clear]' === strtolower( $t ) ) {
			return FieldValue::clear();
		}
		if ( 'parent' === strtolower( $t ) ) {
			return FieldValue::unset(); // WooCommerce's export of a variation whose stock the parent manages: leave it so.
		}
		$neg = '-' === $t[0];
		$num = PriceParser::parse( $neg ? substr( $t, 1 ) : $t, $decimal, $thousand );
		if ( FieldValue::VALUE === $num->kind && 1 === preg_match( '/^(\d+)(?:\.0+)?$/', (string) $num->value, $m ) ) {
			$n = (int) $m[1];
			return FieldValue::of( (string) ( $neg ? -$n : $n ) );
		}
		return FieldValue::error( 'invalid_stock' );
	}
}
