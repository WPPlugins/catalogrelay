<?php
/**
 * Plugin bootstrap API.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Loader;

use Rotosix\CatalogRelay\Vendor\Core\Lifecycle\Activator;
use Rotosix\CatalogRelay\Vendor\Core\Lifecycle\Deactivator;

/**
 * Entry points called from a product's main file.
 *
 * Main file pattern (see tools/README.md):
 *   register_activation_hook( __FILE__, function ( $network_wide ) { Bootstrap::activate( my_descriptor(), $network_wide ); } );
 *   register_deactivation_hook( __FILE__, function ( $network_wide ) { Bootstrap::deactivate( my_descriptor(), (bool) $network_wide ); } );
 *   add_action( 'plugins_loaded', function () { Bootstrap::register( my_descriptor() ); }, 1 );
 */
final class Bootstrap {

	/**
	 * Register the product: registry entry, maintenance hooks, container boot (priority 10), election (init priority 1).
	 * Cheap by design: no database access, no translation calls.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 */
	public static function register( ProductDescriptor $d ): void {
		SharedHooks::load();
		$entry = Registry::entry( $d );
		add_filter(
			ROTOSIX_HOOK_REGISTRY,
			static function ( $registry ) use ( $entry ) {
				$registry   = is_array( $registry ) ? $registry : array();
				$registry[] = $entry;
				return $registry;
			}
		);
		$hooks = Registry::maintenanceHooks( $d );
		add_filter(
			ROTOSIX_HOOK_MAINTENANCE_HOOKS,
			static function ( $existing ) use ( $hooks ) {
				$existing = is_array( $existing ) ? $existing : array();
				return array_values( array_unique( array_merge( $existing, $hooks ) ) );
			}
		);
		add_action(
			'plugins_loaded',
			static function () use ( $d ) {
				Container::boot( $d );
			},
			10
		);
		add_action(
			'init',
			static function () use ( $d ) {
				Negotiator::run( $d->id );
			},
			1
		);
	}

	/**
	 * Activation: create tables, schedule maintenance events.
	 *
	 * @param ProductDescriptor $d            Product.
	 * @param bool              $network_wide Network activation.
	 * @return void
	 */
	public static function activate( ProductDescriptor $d, bool $network_wide = false ): void {
		Activator::activate( $d, $network_wide );
	}

	/**
	 * Deactivation: clear scheduled hooks and transients (on every site for a network deactivation), keep data.
	 *
	 * @param ProductDescriptor $d            Product.
	 * @param bool              $network_wide Network deactivation.
	 * @return void
	 */
	public static function deactivate( ProductDescriptor $d, bool $network_wide = false ): void {
		Deactivator::deactivate( $d, $network_wide );
	}
}
