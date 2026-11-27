<?php
/**
 * Snapshot adapter: product status (P09-FR-005, FR-012).
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Ledger;

use Rotosix\CatalogRelay\Vendor\Core\Exception\RestoreFailed;
use Rotosix\CatalogRelay\Vendor\Core\Ledger\SnapshotFingerprintInterface;
use Rotosix\CatalogRelay\Vendor\Core\Plan\DryRunGuard;
use Rotosix\CatalogRelay\Vendor\Core\Plan\Fingerprint;

/**
 * Reference: product id; the declared field is the post status.
 */
final class StatusAdapter implements SnapshotFingerprintInterface {

	const ID = 'catalogrelay.status';

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id(): string {
		return self::ID;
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
	 * Snapshot.
	 *
	 * @param string $ref Product id.
	 * @return array|null
	 */
	public function capture( string $ref ): ?array {
		$p = ProductSnapshot::load( $ref );
		return $p ? array( 'status' => (string) $p->get_status( 'edit' ) ) : null;
	}

	/**
	 * Fingerprint.
	 *
	 * @param string $ref Product id.
	 * @return string|null
	 */
	public function fingerprint( string $ref ): ?string {
		$p = ProductSnapshot::load( $ref );
		return $p ? Fingerprint::of( array( 'status' => self::published( (string) $p->get_status( 'edit' ) ) ) ) : null;
	}

	/**
	 * Fingerprint of a snapshot.
	 *
	 * @param array $snapshot Snapshot.
	 * @return string
	 */
	public function fingerprintOf( array $snapshot ): string {
		return Fingerprint::of( array( 'status' => self::published( (string) ( $snapshot['status'] ?? '' ) ) ) );
	}

	/**
	 * "Scheduled" and "published" are one state: WordPress turns one into the other by the post date alone (a scheduled
	 * product restored after its date is stored as published).
	 *
	 * @param string $status Post status.
	 * @return string
	 */
	public static function published( string $status ): string {
		return 'future' === $status ? 'publish' : $status;
	}

	/**
	 * Restore.
	 *
	 * @param string $ref      Product id.
	 * @param array  $snapshot Snapshot.
	 * @return void
	 * @throws RestoreFailed When the product is gone.
	 */
	public function restore( string $ref, array $snapshot ): void {
		DryRunGuard::assertWritable( 'StatusAdapter::restore' );
		$p = ProductSnapshot::load( $ref );
		if ( ! $p || empty( $snapshot['status'] ) ) {
			throw new RestoreFailed( 'Product ' . $ref . ' cannot be restored.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the message is returned as JSON or escaped on render, never echoed raw.
		}
		$p->set_status( (string) $snapshot['status'] );
		$p->save();
		ProductSnapshot::syncParent( $p );
	}
}
