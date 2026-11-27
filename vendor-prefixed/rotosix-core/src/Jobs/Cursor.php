<?php
/**
 * Versioned job cursor envelope.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Jobs;

use Rotosix\CatalogRelay\Vendor\Core\Testing\SimulatedKill;

/**
 * Cursor JSON is {"e":1,"v":<job type cursor version>,"d":{...},"x":1?}. "x" marks "source exhausted" so a job that only
 * waits for retries never asks the type for another chunk.
 */
final class Cursor {

	const ENVELOPE = 1;

	/**
	 * Encode a cursor.
	 *
	 * @param array $data      Cursor data.
	 * @param int   $version   Job type cursor version.
	 * @param bool  $exhausted Whether the source has no more chunks.
	 * @return string
	 */
	public static function encode( array $data, int $version, bool $exhausted = false ): string {
		$env = array(
			'e' => self::ENVELOPE,
			'v' => $version,
			'd' => (object) $data,
		);
		if ( $exhausted ) {
			$env['x'] = 1;
		}
		return (string) wp_json_encode( $env, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	/**
	 * Whether a stored cursor marks the source as exhausted (the job then only waits for retries).
	 *
	 * @param string|null $json Stored JSON.
	 * @return bool
	 */
	public static function exhausted( ?string $json ): bool {
		$env = null === $json || '' === $json ? null : json_decode( $json, true );
		return is_array( $env ) && ! empty( $env['x'] );
	}

	/**
	 * Decode a stored cursor for a job type, migrating older versions.
	 *
	 * @param string|null      $json Stored JSON (null/empty = fresh job).
	 * @param JobTypeInterface $type Job type.
	 * @return array {ok:bool, data:array, exhausted:bool, reason:string}
	 */
	public static function decode( ?string $json, JobTypeInterface $type ): array {
		$fail = static function ( string $reason ): array {
			return array(
				'ok'        => false,
				'data'      => array(),
				'exhausted' => false,
				'reason'    => $reason,
			);
		};
		if ( null === $json || '' === $json ) {
			return array(
				'ok'        => true,
				'data'      => array(),
				'exhausted' => false,
				'reason'    => '',
			);
		}
		$env = json_decode( $json, true );
		if ( ! is_array( $env ) || ! isset( $env['e'], $env['v'] ) || ! is_array( $env['d'] ?? null ) ) {
			return $fail( 'corrupt_cursor' );
		}
		if ( self::ENVELOPE !== (int) $env['e'] ) {
			return $fail( 'unknown_envelope' );
		}
		$stored  = (int) $env['v'];
		$current = $type->cursorVersion();
		$data    = $env['d'];
		if ( $stored > $current ) {
			return $fail( 'cursor_from_newer_version' );
		}
		if ( $stored < $current ) {
			try {
				$data = $type->migrateCursor( $stored, $data );
			} catch ( SimulatedKill $kill ) {
				throw $kill;
			} catch ( \Throwable $e ) { // Also a TypeError or another \Error of a broken migration: the job is parked, not crashed.
				$data = null;
			}
			if ( null === $data ) {
				return $fail( 'cursor_not_migratable' );
			}
		}
		return array(
			'ok'        => true,
			'data'      => $data,
			'exhausted' => ! empty( $env['x'] ),
			'reason'    => '',
		);
	}
}
