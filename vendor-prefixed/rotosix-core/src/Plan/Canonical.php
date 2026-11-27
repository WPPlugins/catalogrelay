<?php
/**
 * Canonical JSON for fingerprints and hashes (design 6.3).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Plan;

/**
 * Deterministic encoding: keys of associative arrays are sorted recursively, every scalar becomes a string (10, 10.0 and
 * "10" are the same value, matching what WordPress meta reads back), null gets a sentinel so it differs from "".
 */
final class Canonical {

	const NULL_SENTINEL = "\0null";

	/**
	 * Normalise a value.
	 *
	 * @param mixed $value Value.
	 * @return mixed Arrays and strings only.
	 */
	public static function normalize( $value ) {
		if ( null === $value ) {
			return self::NULL_SENTINEL;
		}
		if ( is_bool( $value ) ) {
			return $value ? '1' : '';
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			return (string) $value;
		}
		if ( is_object( $value ) ) {
			$value = $value instanceof \JsonSerializable ? $value->jsonSerialize() : get_object_vars( $value );
			if ( ! is_array( $value ) ) {
				return self::normalize( $value );
			}
		}
		if ( is_array( $value ) ) {
			$is_list = array_keys( $value ) === range( 0, count( $value ) - 1 );
			if ( ! $is_list ) {
				ksort( $value, SORT_STRING );
			}
			foreach ( $value as $k => $v ) {
				$value[ $k ] = self::normalize( $v );
			}
			return $value;
		}
		return (string) $value;
	}

	/**
	 * Canonical JSON text.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public static function json( $value ): string {
		$json = json_encode( self::normalize( $value ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- also used without WordPress loaded.
		return false === $json ? '' : $json;
	}
}
