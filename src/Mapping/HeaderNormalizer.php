<?php
/**
 * Header comparison key.
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Mapping;

/**
 * Lower case, punctuation to single spaces: "Weight (kg)" and "weight_kg" compare equal, "Attribute 1 value(s)" becomes "attribute 1 values".
 */
final class HeaderNormalizer {

	/**
	 * Normalize a header cell.
	 *
	 * @param string $header Header text.
	 * @return string
	 */
	public static function key( string $header ): string {
		$h = trim( $header );
		if ( 0 === strncmp( $h, "\xEF\xBB\xBF", 3 ) ) {
			$h = substr( $h, 3 );
		}
		$h = strtolower( $h );
		$h = (string) preg_replace( '/\(s\)/', 's', $h );
		$h = (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $h );
		return trim( $h );
	}
}
