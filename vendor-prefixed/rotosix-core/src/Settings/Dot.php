<?php
/**
 * Dot-path helpers for nested arrays.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Settings;

/**
 * Settings are stored as nested arrays addressed by dot paths ("ops.delete_on_uninstall").
 */
final class Dot {

	/**
	 * Read a value.
	 *
	 * @param array  $data    Data.
	 * @param string $path    Dot path.
	 * @param mixed  $default Fallback when missing.
	 * @return mixed
	 */
	public static function get( array $data, string $path, $default = null ) {
		if ( array_key_exists( $path, $data ) ) {
			return $data[ $path ];
		}
		$node = $data;
		foreach ( explode( '.', $path ) as $segment ) {
			if ( ! is_array( $node ) || ! array_key_exists( $segment, $node ) ) {
				return $default;
			}
			$node = $node[ $segment ];
		}
		return $node;
	}

	/**
	 * Whether a path exists.
	 *
	 * @param array  $data Data.
	 * @param string $path Dot path.
	 * @return bool
	 */
	public static function has( array $data, string $path ): bool {
		$sentinel = new \stdClass();
		return self::get( $data, $path, $sentinel ) !== $sentinel;
	}

	/**
	 * Write a value (creates intermediate arrays).
	 *
	 * @param array  $data  Data.
	 * @param string $path  Dot path.
	 * @param mixed  $value Value.
	 * @return array Updated copy.
	 */
	public static function set( array $data, string $path, $value ): array {
		$ref = &$data;
		foreach ( explode( '.', $path ) as $segment ) {
			if ( ! isset( $ref[ $segment ] ) || ! is_array( $ref[ $segment ] ) ) {
				$ref[ $segment ] = array();
			}
			$ref = &$ref[ $segment ];
		}
		$ref = $value;
		return $data;
	}

	/**
	 * Remove a path (parents left empty are pruned).
	 *
	 * @param array  $data Data.
	 * @param string $path Dot path.
	 * @return array Updated copy.
	 */
	public static function unset( array $data, string $path ): array {
		if ( array_key_exists( $path, $data ) ) {
			unset( $data[ $path ] );
			return $data;
		}
		$segments = explode( '.', $path );
		$head     = array_shift( $segments );
		if ( ! isset( $data[ $head ] ) || ! is_array( $data[ $head ] ) ) {
			return $data;
		}
		if ( ! $segments ) {
			unset( $data[ $head ] );
			return $data;
		}
		$data[ $head ] = self::unset( $data[ $head ], implode( '.', $segments ) );
		if ( ! $data[ $head ] ) {
			unset( $data[ $head ] ); // Prune parents left empty.
		}
		return $data;
	}
}
