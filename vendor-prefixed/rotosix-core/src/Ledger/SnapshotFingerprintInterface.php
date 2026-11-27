<?php
/**
 * Optional snapshot adapter contract: fingerprint of a snapshot.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Ledger;

/**
 * For an adapter whose fingerprint is a projection of what capture() returns. The ledger then takes a snapshot with one
 * read of the object instead of two (capture, then fingerprint), and the stored fingerprint describes exactly the stored
 * snapshot. fingerprintOf( capture( $ref ) ) must equal fingerprint( $ref ) for every existing object.
 */
interface SnapshotFingerprintInterface extends SnapshotAdapterInterface {

	/**
	 * Fingerprint of the object in the state a snapshot describes.
	 *
	 * @param array $snapshot Snapshot from capture() (an existing object).
	 * @return string
	 */
	public function fingerprintOf( array $snapshot ): string;
}
