<?php
/**
 * Fault injection points (CORE-NFR-07).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Testing;

use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;

/**
 * Engines call FaultInjector::at() at the points where a process death matters. Inert unless ROTOSIX_TESTING is defined.
 * A test hooks the action {prefix}core_fault_point( $point, $context ) and throws SimulatedKill (or calls posix_kill).
 *
 * Points: after_started, after_process, after_done, before_cursor_commit (jobs, design 6.2);
 * ledger_after_capture, ledger_after_write, rollback_after_restore (ledger).
 */
final class FaultInjector {

	/**
	 * Fire a fault point.
	 *
	 * @param ProductDescriptor $d       Product.
	 * @param string            $point   Point name.
	 * @param array             $context Context (job id, item key, ...).
	 * @return void
	 */
	public static function at( ProductDescriptor $d, string $point, array $context = array() ): void {
		if ( ! defined( 'ROTOSIX_TESTING' ) || ! ROTOSIX_TESTING ) {
			return;
		}
		do_action( $d->prefix . 'core_fault_point', $point, $context );
	}
}
