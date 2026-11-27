<?php
/**
 * Ledger facade (CORE-FR-005).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Ledger;

use Rotosix\CatalogRelay\Vendor\Core\Loader\Container;
use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;

/**
 * Static entry points of the snapshot ledger for the product that owns this library copy.
 */
final class Ledger {

	/**
	 * Register an adapter (the "option" and "postmeta" adapters are registered by the ledger module).
	 *
	 * @param SnapshotAdapterInterface $adapter Adapter.
	 * @return void
	 */
	public static function registerAdapter( SnapshotAdapterInterface $adapter ): void {
		AdapterRegistry::register( $adapter );
	}

	/**
	 * Open a batch.
	 *
	 * @param string $type Batch type.
	 * @param array  $opts label, rollbackable (true; always false without snapshots), snapshots (= rollbackable), expires_at (default created + retention; null = never), plan_id, job_id, summary, created_by.
	 * @return Batch
	 */
	public static function beginBatch( string $type, array $opts = array() ): Batch {
		return self::service()->beginBatch( $type, $opts );
	}

	/**
	 * beginBatch() for an explicit product.
	 *
	 * @param ProductDescriptor $d    Product.
	 * @param string            $type Batch type.
	 * @param array             $opts Options.
	 * @return Batch
	 */
	public static function beginBatchFor( ProductDescriptor $d, string $type, array $opts = array() ): Batch {
		return ( new LedgerService( $d ) )->beginBatch( $type, $opts );
	}

	/**
	 * Load a batch of a product.
	 *
	 * @param ProductDescriptor $d  Product.
	 * @param int               $id Batch.
	 * @return Batch|null
	 */
	public static function batchFor( ProductDescriptor $d, int $id ): ?Batch {
		return ( new LedgerService( $d ) )->batch( $id );
	}

	/**
	 * Mark a batch as committed.
	 *
	 * @param int $id Batch.
	 * @return bool
	 */
	public static function commitBatch( int $id ): bool {
		return self::service()->commitBatch( $id );
	}

	/**
	 * Snapshot an object, then run $write.
	 *
	 * @param Batch    $b         Batch.
	 * @param string   $adapterId Adapter id.
	 * @param string   $ref       Object reference.
	 * @param callable $write     Write.
	 * @param array    $opts      email: personal data subject.
	 * @return void
	 */
	public static function guardedWrite( Batch $b, string $adapterId, string $ref, callable $write, array $opts = array() ): void {
		self::service()->guardedWrite( $b, $adapterId, $ref, $write, $opts );
	}

	/**
	 * Set values of an object's stored snapshot that its fingerprint does not cover (what a later write of the object in
	 * the same batch makes).
	 *
	 * @param Batch  $b         Batch.
	 * @param string $adapterId Adapter id.
	 * @param string $ref       Object reference.
	 * @param array  $values    Top-level keys of the snapshot to set.
	 * @return bool Whether the stored snapshot holds the values.
	 */
	public static function amendSnapshot( Batch $b, string $adapterId, string $ref, array $values ): bool {
		return self::service()->amendSnapshot( $b, $adapterId, $ref, $values );
	}

	/**
	 * Start rolling a batch back.
	 *
	 * @param int   $id   Batch.
	 * @param array $opts exclusive_group, force_rows, inline_s.
	 * @return int Rollback job id.
	 */
	public static function rollbackBatch( int $id, array $opts = array() ): int {
		return self::service()->rollbackBatch( $id, $opts );
	}

	/**
	 * Force-restore one conflicting row.
	 *
	 * @param int  $rowId   Row.
	 * @param bool $confirm Must be true.
	 * @return void
	 */
	public static function forceRestore( int $rowId, bool $confirm = false ): void {
		self::service()->forceRestore( $rowId, $confirm );
	}

	/**
	 * Expire a batch (delete snapshots, keep the summary).
	 *
	 * @param int $id Batch.
	 * @return bool
	 */
	public static function expireBatch( int $id ): bool {
		return self::service()->expireBatch( $id );
	}

	/**
	 * Keyset page of rows (read-only).
	 *
	 * @param int   $batchId Batch.
	 * @param array $q       states, adapter, after_id, limit, with_snapshot.
	 * @return RowPage
	 */
	public static function rows( int $batchId, array $q = array() ): RowPage {
		return self::service()->rows( $batchId, $q );
	}

	/**
	 * Keyset page of batches (read-only).
	 *
	 * @param array $q batch_type, status, rollbackable, after_id, limit.
	 * @return BatchPage
	 */
	public static function batches( array $q = array() ): BatchPage {
		return self::service()->batches( $q );
	}

	/**
	 * Compare an object with its snapshot.
	 *
	 * @param int $rowId Row.
	 * @return string unchanged|changed|gone
	 */
	public static function currentVsSnapshot( int $rowId ): string {
		return self::service()->currentVsSnapshot( $rowId );
	}

	/**
	 * Quarantine objects through a quarantine-capable adapter.
	 *
	 * @param Batch    $b         Batch.
	 * @param string   $adapterId Adapter.
	 * @param string[] $refs      References.
	 * @param string   $until     Quarantine expiry (UTC).
	 * @return array
	 */
	public static function quarantine( Batch $b, string $adapterId, array $refs, string $until = '' ): array {
		return self::service()->quarantine( $b, $adapterId, $refs, $until );
	}

	/**
	 * Release a quarantined row.
	 *
	 * @param int $rowId Row.
	 * @return void
	 */
	public static function release( int $rowId ): void {
		self::service()->release( $rowId );
	}

	/**
	 * Service of the bound product.
	 *
	 * @return LedgerService
	 */
	private static function service(): LedgerService {
		return new LedgerService( Container::requireCurrent() );
	}
}
