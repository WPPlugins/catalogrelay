<?php
/**
 * Plan storage quota (AC-004-8).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Plan;

use Rotosix\CatalogRelay\Vendor\Core\Exception\PlanQuotaExceeded;
use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;
use Rotosix\CatalogRelay\Vendor\Core\Loader\Schema;

/**
 * Per-site limit (default 50 MB) over the estimated size of stored plans.
 */
final class PlanQuota {

	/**
	 * Bytes in use.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return int
	 */
	public static function used( ProductDescriptor $d ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(size_bytes), 0) FROM %i', Schema::table( $d, 'plans' ) ) );
	}

	/**
	 * Limit in bytes.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return int
	 */
	public static function limit( ProductDescriptor $d ): int {
		return max( 1, (int) apply_filters( $d->prefix . 'core_plan_quota_bytes', $d->planQuotaBytes ) );
	}

	/**
	 * Fail when no room is left; one cleanup of expired plans is attempted first.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 * @throws PlanQuotaExceeded When the quota is exhausted.
	 */
	public static function check( ProductDescriptor $d ): void {
		if ( self::used( $d ) < self::limit( $d ) ) {
			return;
		}
		PlanCleanup::run( $d );
		if ( self::used( $d ) >= self::limit( $d ) ) {
			throw new PlanQuotaExceeded( 'Plan storage is full: please delete old plans first.' );
		}
	}
}
