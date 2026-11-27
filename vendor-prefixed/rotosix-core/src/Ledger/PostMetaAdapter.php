<?php
/**
 * Built-in adapter for post meta.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Ledger;

use Rotosix\CatalogRelay\Vendor\Core\Exception\RestoreFailed;
use Rotosix\CatalogRelay\Vendor\Core\Plan\DryRunGuard;
use Rotosix\CatalogRelay\Vendor\Core\Plan\Fingerprint;

/**
 * Reference is "{post_id}:{meta_key}". Multi-value meta keeps its order. A missing post is "object does not exist";
 * a missing key on an existing post is an empty snapshot (restoring it deletes the key).
 */
final class PostMetaAdapter implements SnapshotFingerprintInterface {

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'postmeta';
	}

	/**
	 * Capabilities.
	 *
	 * @return string[]
	 */
	public function capabilities(): array {
		return array( 'capture', 'fingerprint', 'restore' );
	}

	/**
	 * Split a reference.
	 *
	 * @param string $ref Reference.
	 * @return array {int, string}
	 */
	private function parse( string $ref ): array {
		$pos = strpos( $ref, ':' );
		if ( false === $pos ) {
			return array( 0, '' );
		}
		return array( (int) substr( $ref, 0, $pos ), substr( $ref, $pos + 1 ) );
	}

	/**
	 * Stored values (null when the post does not exist).
	 *
	 * @param string $ref Reference.
	 * @return array|null
	 */
	private function values( string $ref ): ?array {
		list( $post_id, $key ) = $this->parse( $ref );
		if ( $post_id < 1 || '' === $key || ! get_post( $post_id ) ) {
			return null;
		}
		wp_cache_delete( $post_id, 'post_meta' );
		return array_values( (array) get_post_meta( $post_id, $key, false ) );
	}

	/**
	 * Snapshot.
	 *
	 * @param string $ref Reference.
	 * @return array|null
	 */
	public function capture( string $ref ): ?array {
		$values = $this->values( $ref );
		return null === $values ? null : SnapshotCodec::withPhp( array( 'values' => $values ), 'values' );
	}

	/**
	 * Fingerprint.
	 *
	 * @param string $ref Reference.
	 * @return string|null
	 */
	public function fingerprint( string $ref ): ?string {
		$values = $this->values( $ref );
		return null === $values ? null : Fingerprint::of( array( 'values' => $values ) );
	}

	/**
	 * Fingerprint of a snapshot.
	 *
	 * @param array $snapshot Snapshot.
	 * @return string
	 */
	public function fingerprintOf( array $snapshot ): string {
		return Fingerprint::of( array( 'values' => array_values( (array) SnapshotCodec::phpValue( $snapshot, 'values' ) ) ) );
	}

	/**
	 * Restore.
	 *
	 * @param string $ref      Reference.
	 * @param array  $snapshot Snapshot.
	 * @return void
	 * @throws RestoreFailed When the meta cannot be put back.
	 */
	public function restore( string $ref, array $snapshot ): void {
		DryRunGuard::assertWritable( 'PostMetaAdapter::restore' );
		list( $post_id, $key ) = $this->parse( $ref );
		if ( $post_id < 1 || '' === $key || ! get_post( $post_id ) ) {
			throw new RestoreFailed( 'The post of ' . $ref . ' does not exist.' );
		}
		$values = array_values( (array) SnapshotCodec::phpValue( $snapshot, 'values' ) );
		// The *_metadata() functions write the post that was read (the *_post_meta() ones move a revision's meta to its
		// parent) and un-slash the key as they do the value.
		$slashed = wp_slash( $key );
		// update_metadata() rewrites every row of the key, so it only restores a single value over at most one current row.
		if ( 1 === count( $values ) && count( (array) $this->values( $ref ) ) <= 1 ) {
			update_metadata( 'post', $post_id, $slashed, wp_slash( $values[0] ) );
		} else {
			delete_metadata( 'post', $post_id, $slashed );
			foreach ( $values as $value ) {
				add_metadata( 'post', $post_id, $slashed, wp_slash( $value ) );
			}
		}
		if ( $this->fingerprint( $ref ) !== Fingerprint::of( array( 'values' => $values ) ) ) {
			throw new RestoreFailed( 'Post meta ' . $ref . ' does not match its snapshot after restoring.' );
		}
	}
}
