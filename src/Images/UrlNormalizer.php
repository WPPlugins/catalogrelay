<?php
/**
 * URL normalisation for image downloads (P09-FR-008, FR-016).
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Images;

/**
 * Lower-cases scheme and host, drops the fragment and a default port, so the same image has one key.
 */
final class UrlNormalizer {

	/**
	 * Normalize.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function normalize( string $url ): string {
		$url   = trim( $url );
		$parts = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- also used without WordPress.
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return $url;
		}
		$scheme = strtolower( $parts['scheme'] );
		$host   = strtolower( $parts['host'] );
		$port   = isset( $parts['port'] ) ? (int) $parts['port'] : 0;
		if ( ( 'http' === $scheme && 80 === $port ) || ( 'https' === $scheme && 443 === $port ) ) {
			$port = 0;
		}
		$out = $scheme . '://' . $host . ( $port ? ':' . $port : '' ) . ( $parts['path'] ?? '/' );
		if ( isset( $parts['query'] ) ) {
			$out .= '?' . $parts['query'];
		}
		return $out;
	}

	/**
	 * Hash stored on the attachment.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function hash( string $url ): string {
		return sha1( self::normalize( $url ) );
	}
}
