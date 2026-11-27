<?php
/**
 * Snapshot storage encoding.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Ledger;

/**
 * JSON, compressed (gzip + base64, snap_enc = 1) above 2 KB.
 */
final class SnapshotCodec {

	const COMPRESS_ABOVE = 2048;

	/**
	 * Encode a snapshot for storage.
	 *
	 * @param array $snapshot Snapshot.
	 * @return array {string stored, int enc}
	 */
	public static function encode( array $snapshot ): array {
		$json = (string) wp_json_encode( $snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( strlen( $json ) > self::COMPRESS_ABOVE && function_exists( 'gzcompress' ) ) {
			$packed = gzcompress( $json, 6 );
			if ( false !== $packed ) {
				return array( base64_encode( $packed ), 1 ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- storage encoding, not obfuscation.
			}
		}
		return array( $json, 0 );
	}

	/**
	 * Decode a stored snapshot.
	 *
	 * @param string|null $stored Stored text.
	 * @param int         $enc    snap_enc.
	 * @return array|null
	 */
	public static function decode( ?string $stored, int $enc ): ?array {
		if ( null === $stored || '' === $stored ) {
			return null;
		}
		if ( 1 === $enc ) {
			$raw    = base64_decode( $stored, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- storage encoding.
			$stored = false === $raw ? '' : (string) @gzuncompress( $raw ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a corrupt snapshot decodes to null.
		}
		$data = json_decode( $stored, true );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Keep the PHP form of a snapshot value that JSON would not give back unchanged (objects come back as arrays,
	 * invalid UTF-8 is rewritten): it is added under "php" as WordPress stores it (maybe_serialize, base64).
	 *
	 * @param array  $snapshot Snapshot.
	 * @param string $key      Key of the value.
	 * @return array
	 */
	public static function withPhp( array $snapshot, string $key ): array {
		$value = $snapshot[ $key ] ?? null;
		$json  = wp_json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( false === $json || json_decode( $json, true ) !== $value ) {
			$snapshot['php'] = base64_encode( (string) maybe_serialize( $value ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- storage encoding, not obfuscation.
		}
		return $snapshot;
	}

	/**
	 * A snapshot value, from its PHP form when withPhp() kept one.
	 *
	 * @param array  $snapshot Snapshot.
	 * @param string $key      Key of the value.
	 * @return mixed
	 */
	public static function phpValue( array $snapshot, string $key ) {
		if ( isset( $snapshot['php'] ) && is_string( $snapshot['php'] ) ) {
			$raw = base64_decode( $snapshot['php'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- storage encoding.
			if ( false !== $raw ) {
				return maybe_unserialize( $raw ); // The ledger's own table, as trusted as the options it was read from.
			}
		}
		return $snapshot[ $key ] ?? null;
	}
}
