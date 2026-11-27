<?php
/**
 * Price parsing with the store's separators (P09-FR-010, NFR-008, design 6.4).
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Mapping;

/**
 * Never guesses: a value that only parses with swapped separators is "ambiguous_decimal", not a price.
 */
final class PriceParser {

	/**
	 * Parse a price cell.
	 *
	 * @param string $raw      Cell.
	 * @param string $decimal  Decimal separator of the store or file.
	 * @param string $thousand Thousand separator.
	 * @return FieldValue
	 */
	public static function parse( string $raw, string $decimal = '.', string $thousand = ',' ): FieldValue {
		// No-break, narrow no-break and thin spaces group thousands like a space; a typographic apostrophe like ' (Swiss).
		$t = trim( str_replace( array( "\xC2\xA0", "\xE2\x80\xAF", "\xE2\x80\x89", "\xE2\x80\x99" ), array( ' ', ' ', ' ', "'" ), $raw ) );
		if ( '' === $t ) {
			return FieldValue::unset();
		}
		if ( '[clear]' === strtolower( $t ) ) {
			return FieldValue::clear();
		}
		if ( '-' === $t[0] || 1 !== preg_match( '/^[0-9., \x27]+$/', $t ) ) {
			return FieldValue::error( 'invalid_price' );
		}
		$norm = self::normalize( $t, $decimal, $thousand );
		if ( null !== $norm ) {
			return FieldValue::of( $norm );
		}
		// The other decimal mark (with the store's decimal mark as the grouping) also covers stores whose thousands
		// separator is a space or nothing.
		if ( null !== self::normalize( $t, '.' === $decimal ? ',' : '.', $decimal ) ) {
			return FieldValue::error( 'ambiguous_decimal' );
		}
		return FieldValue::error( 'invalid_price' );
	}

	/**
	 * Match a number against one separator pair and return it with a dot decimal.
	 *
	 * @param string $t        Text.
	 * @param string $decimal  Decimal separator.
	 * @param string $thousand Thousand separator.
	 * @return string|null
	 */
	private static function normalize( string $t, string $decimal, string $thousand ): ?string {
		$d  = preg_quote( $decimal, '/' );
		$th = preg_quote( $thousand, '/' );
		if ( false !== strpbrk( $t, " '" ) ) {
			// A space or apostrophe only ever groups thousands: "1 234,50" and "1'234.50", never "12 50" or "19'99".
			return 1 === preg_match( '/^\d{1,3}(?:[ \x27]\d{3})+(?:' . $d . '\d+)?$/', $t ) ? str_replace( array( ' ', "'", $decimal ), array( '', '', '.' ), $t ) : null;
		}
		if ( 1 === preg_match( '/^\d+(?:' . $d . '\d+)?$/', $t ) || 1 === preg_match( '/^\d{1,3}(?:' . $th . '\d{3})+(?:' . $d . '\d+)?$/', $t ) ) {
			return str_replace( $decimal, '.', str_replace( $thousand, '', $t ) );
		}
		return null;
	}
}
