<?php
/**
 * Snapshot adapter contract.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Ledger;

/**
 * Teaches the ledger how to snapshot, fingerprint and restore one kind of object. The library ships adapters for options
 * and post meta; everything else belongs to the products. Object references are 1-128 characters (guardedWrite() refuses
 * longer ones). The ledger table compares them with the site's collation (case-, accent- and trailing-space-insensitive):
 * guardedWrite() refuses a reference that differs from another one in the same batch only that way, so an adapter whose
 * objects are told apart by case (file paths, for example) must encode its references (a hash, for example).
 */
interface SnapshotAdapterInterface {

	/**
	 * Adapter id, for example "option" or "postmeta" (at most 40 characters).
	 *
	 * @return string
	 */
	public function id(): string;

	/**
	 * Declared capabilities. Registration fails unless capture, fingerprint and restore are all present (AC-005-9).
	 *
	 * @return string[]
	 */
	public function capabilities(): array;

	/**
	 * Serialisable snapshot of the object; null when the object does not exist.
	 * For a missing object the ledger later calls restore( $ref, array() ), which must make the object absent again.
	 *
	 * @param string $ref Object reference.
	 * @return array|null
	 */
	public function capture( string $ref ): ?array;

	/**
	 * Hash of the declared fields of the object's current state; null when the object does not exist.
	 *
	 * @param string $ref Object reference.
	 * @return string|null
	 */
	public function fingerprint( string $ref ): ?string;

	/**
	 * Put the object back as captured.
	 *
	 * @param string $ref      Object reference.
	 * @param array  $snapshot Snapshot from capture() (empty array = make the object absent).
	 * @return void
	 * @throws \Rotosix\CatalogRelay\Vendor\Core\Exception\RestoreFailed When the state could not be restored.
	 */
	public function restore( string $ref, array $snapshot ): void;
}
