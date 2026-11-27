<?php
/**
 * Lifecycle module (CORE-FR-010).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Lifecycle;

use Rotosix\CatalogRelay\Vendor\Core\Loader\ModuleInterface;
use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;

/**
 * Always loaded: cron self-heal (admin, cron and CLI requests, never the front end) and, on multisite, the creation and
 * deletion of sites.
 */
final class LifecycleModule implements ModuleInterface {

	/**
	 * Module id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'lifecycle';
	}

	/**
	 * Register the self-heal and the multisite hooks.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 */
	public function boot( ProductDescriptor $d ): void {
		$heal = static function () use ( $d ) {
			Activator::scheduleEvents( $d );
		};
		if ( is_admin() ) {
			add_action( 'admin_init', $heal );
		} elseif ( wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			add_action( 'init', $heal ); // Sites driven only by WP-Cron or WP-CLI migrate in those requests too (Migrator::contextAllowsMigration()).
		}
		if ( is_multisite() ) {
			add_action(
				'wp_initialize_site',
				static function ( $site ) use ( $d ) {
					if ( self::networkActive( $d ) ) {
						Activator::initializeSite( $d, (int) $site->blog_id );
					}
				}
			);
			add_filter(
				'wpmu_drop_tables',
				static function ( $tables, $site_id ) use ( $d ) {
					return self::dropTables( $d, $tables, (int) $site_id );
				},
				10,
				2
			);
		}
	}

	/**
	 * Whether the product is network-activated. A plugin active on the main site only is loaded in Network Admin and
	 * WP-CLI too, where sites are created, and must not install itself into them.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return bool
	 */
	private static function networkActive( ProductDescriptor $d ): bool {
		$active = get_site_option( 'active_sitewide_plugins', array() );
		return '' !== $d->file && is_array( $active ) && isset( $active[ plugin_basename( $d->file ) ] );
	}

	/**
	 * Tables WordPress drops with a deleted site: add this product's library tables and declared tables (the same list as
	 * the uninstall). Deleting a site removes its data, so the uninstall switch does not apply.
	 *
	 * @param ProductDescriptor $d       Product.
	 * @param mixed             $tables  Table names so far.
	 * @param int               $site_id Deleted site.
	 * @return array
	 */
	private static function dropTables( ProductDescriptor $d, $tables, int $site_id ): array {
		global $wpdb;
		$tables   = is_array( $tables ) ? $tables : array();
		$prefix   = $wpdb->get_blog_prefix( $site_id ) . $d->prefix;
		$declared = isset( $d->uninstall['tables'] ) ? (array) $d->uninstall['tables'] : array();
		foreach ( array_merge( array( $d->logPolicy()->table ), UninstallRunner::LIB_TABLES, $declared ) as $suffix ) {
			$tables[] = $prefix . $suffix;
		}
		return array_values( array_unique( $tables ) );
	}

	/**
	 * No menu items.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return array
	 */
	public function menuItems( ProductDescriptor $d ): array {
		return array();
	}

	/**
	 * No health tests.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return array
	 */
	public function healthTests( ProductDescriptor $d ): array {
		return array();
	}

	/**
	 * No cron events.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return array
	 */
	public function cronEvents( ProductDescriptor $d ): array {
		return array();
	}
}
