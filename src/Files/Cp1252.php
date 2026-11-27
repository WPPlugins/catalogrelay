<?php
/**
 * Windows-1252 to UTF-8 map.
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Files;

/**
 * Byte-wise conversion without iconv or mbstring. Undefined bytes (0x81, 0x8D, 0x8F, 0x90, 0x9D) become U+FFFD.
 */
final class Cp1252 {

	/**
	 * Code points of 0x80-0x9F.
	 */
	const HIGH = array(
		0x20AC,
		0xFFFD,
		0x201A,
		0x0192,
		0x201E,
		0x2026,
		0x2020,
		0x2021,
		0x02C6,
		0x2030,
		0x0160,
		0x2039,
		0x0152,
		0xFFFD,
		0x017D,
		0xFFFD,
		0xFFFD,
		0x2018,
		0x2019,
		0x201C,
		0x201D,
		0x2022,
		0x2013,
		0x2014,
		0x02DC,
		0x2122,
		0x0161,
		0x203A,
		0x0153,
		0xFFFD,
		0x017E,
		0x0178,
	);

	/**
	 * Replacement table for strtr().
	 *
	 * @var array<string,string>|null
	 */
	private static $map = null;

	/**
	 * UTF-8 bytes of a code point.
	 *
	 * @param int $cp Code point.
	 * @return string
	 */
	public static function utf8( int $cp ): string {
		if ( $cp < 0x80 ) {
			return chr( $cp );
		}
		if ( $cp < 0x800 ) {
			return chr( 0xC0 | ( $cp >> 6 ) ) . chr( 0x80 | ( $cp & 0x3F ) );
		}
		if ( $cp < 0x10000 ) {
			return chr( 0xE0 | ( $cp >> 12 ) ) . chr( 0x80 | ( ( $cp >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $cp & 0x3F ) );
		}
		return chr( 0xF0 | ( $cp >> 18 ) ) . chr( 0x80 | ( ( $cp >> 12 ) & 0x3F ) ) . chr( 0x80 | ( ( $cp >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $cp & 0x3F ) );
	}

	/**
	 * Convert Windows-1252 bytes to UTF-8.
	 *
	 * @param string $bytes Input.
	 * @return string
	 */
	public static function toUtf8( string $bytes ): string {
		if ( null === self::$map ) {
			self::$map = array();
			for ( $b = 0x80; $b <= 0xFF; $b++ ) {
				$cp                     = $b < 0xA0 ? self::HIGH[ $b - 0x80 ] : $b;
				self::$map[ chr( $b ) ] = self::utf8( $cp );
			}
		}
		return strtr( $bytes, self::$map );
	}
}
