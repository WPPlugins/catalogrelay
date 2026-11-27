<?php
/**
 * Quarantine adapter contract.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Ledger;

/**
 * Optional physical isolation ("move away instead of delete"): the library manages the state machine
 * written -> quarantined -> restored | purged and the expiry schedule; the adapter does the physical work.
 * Capabilities must additionally list quarantine, release and purge.
 *
 * quarantine() and release() must be idempotent: a process that dies after the adapter acted but before the row state
 * was saved leaves the row quarantining/releasing, and the next call asks the adapter again for an object that may
 * already have moved.
 */
interface QuarantineAdapterInterface extends SnapshotAdapterInterface {

	/**
	 * Move the object into quarantine.
	 *
	 * @param string $ref Object reference.
	 * @return array {moved:bool, detail:string}
	 */
	public function quarantine( string $ref ): array;

	/**
	 * Bring a quarantined object back.
	 *
	 * @param string $ref      Object reference.
	 * @param array  $snapshot Snapshot.
	 * @return void
	 */
	public function release( string $ref, array $snapshot ): void;

	/**
	 * Delete a quarantined object for good (expiry).
	 *
	 * @param string $ref      Object reference.
	 * @param array  $snapshot Snapshot.
	 * @return void
	 */
	public function purge( string $ref, array $snapshot ): void;
}
