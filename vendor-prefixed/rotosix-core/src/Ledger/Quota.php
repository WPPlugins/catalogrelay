<?php
/**
 * Snapshot quota (AC-005-8).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Ledger;

use Rotosix\CatalogRelay\Vendor\Core\Exception\SnapshotQuotaExceeded;
use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;
use Rotosix\CatalogRelay\Vendor\Core\Loader\Schema;

/**
 * Per-site limit (default 200 MB) on stored snapshot bytes. Batches that never expire count too.
 */
final class Quota {

	/**
	 * Bytes in use.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return int
	 */
	public static function used( ProductDescriptor $d ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(snapshot_bytes), 0) FROM %i', Schema::table( $d, 'ledger_batches' ) ) );
	}

	/**
	 * Limit in bytes.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return int
	 */
	public static function limit( ProductDescriptor $d ): int {
		return max( 1, (int) apply_filters( $d->prefix . 'core_ledger_quota_bytes', $d->ledgerQuotaBytes ) );
	}

	/**
	 * Fail when full, after trying to free expired snapshots.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 * @throws SnapshotQuotaExceeded When still over the limit.
	 */
	public static function check( ProductDescriptor $d ): void {
		if ( self::used( $d ) < self::limit( $d ) ) {
			return;
		}
		LedgerCleanup::run( $d );
		if ( self::used( $d ) >= self::limit( $d ) ) {
			throw new SnapshotQuotaExceeded( 'The snapshot quota is full. Clear expired snapshots, or continue without a rollback point (rollbackable=false, snapshots=false).' );
		}
	}
}
