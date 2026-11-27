<?php
/**
 * Activation handling.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Lifecycle;

use Rotosix\CatalogRelay\Vendor\Core\Loader\Migrator;
use Rotosix\CatalogRelay\Vendor\Core\Loader\Modules;
use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;

/**
 * Creates tables and schedules the maintenance events of the declared modules.
 * Network activation only handles the current site; other sites initialise lazily on their first admin, cron or CLI
 * request, and sites created while the plugin is network-active through wp_initialize_site.
 */
final class Activator {

	/**
	 * Activate for the current site.
	 *
	 * @param ProductDescriptor $d            Product.
	 * @param bool              $network_wide Whether this is a network activation (informational).
	 * @return bool Whether the tables are ready.
	 */
	public static function activate( ProductDescriptor $d, bool $network_wide = false ): bool {
		unset( $network_wide );
		$ok = Migrator::migrate( $d );
		self::scheduleEvents( $d );
		return $ok;
	}

	/**
	 * Schedule recurring events (idempotent; also used as the self-heal).
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 */
	public static function scheduleEvents( ProductDescriptor $d ): void {
		foreach ( Modules::instantiate( $d ) as $module ) {
			foreach ( $module->cronEvents( $d ) as $hook => $recurrence ) {
				if ( '' !== $recurrence && ! wp_next_scheduled( $hook ) ) {
					wp_schedule_event( time() + self::firstRunDelay( $recurrence ), $recurrence, $hook );
				}
			}
		}
	}

	/**
	 * Delay of the first run: an hour, or one interval for shorter recurrences, so that the watchdog re-queues jobs
	 * stalled by a deactivation within minutes of the reactivation (design 5.3).
	 *
	 * @param string $recurrence Recurrence name.
	 * @return int Seconds.
	 */
	private static function firstRunDelay( string $recurrence ): int {
		$schedules = wp_get_schedules();
		$interval  = isset( $schedules[ $recurrence ]['interval'] ) ? (int) $schedules[ $recurrence ]['interval'] : HOUR_IN_SECONDS;
		return max( 1, min( HOUR_IN_SECONDS, $interval ) );
	}

	/**
	 * Initialise a newly created site of a multisite network.
	 *
	 * @param ProductDescriptor $d       Product.
	 * @param int               $blog_id New site id.
	 * @return void
	 */
	public static function initializeSite( ProductDescriptor $d, int $blog_id ): void {
		switch_to_blog( $blog_id );
		try {
			self::activate( $d );
		} finally {
			restore_current_blog();
		}
	}
}
