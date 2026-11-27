<?php
/**
 * Registry entry construction and reading.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Loader;

/**
 * Builds this copy's registry entry and reads the merged registry.
 */
final class Registry {

	/**
	 * Build the entry a product registers at plugins_loaded priority 1.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return array
	 */
	public static function entry( ProductDescriptor $d ): array {
		$menu   = $d->menuItems;
		$health = $d->healthTests;
		foreach ( Modules::instantiate( $d ) as $module ) {
			$menu   = array_merge( $menu, $module->menuItems( $d ) );
			$health = array_merge( $health, $module->healthTests( $d ) );
		}
		return array(
			'schema'       => Version::REGISTRY_SCHEMA,
			'plugin_id'    => $d->id,
			'core_version' => $d->coreVersion,
			'menu_items'   => array_values( $menu ),
			'health_tests' => array_values( $health ),
		);
	}

	/**
	 * The merged, normalised registry: malformed entries are dropped, duplicate plugin ids keep the highest version.
	 *
	 * @return array<int,array>
	 */
	public static function all(): array {
		SharedHooks::load();
		$raw = apply_filters( ROTOSIX_HOOK_REGISTRY, array() );
		return self::normalise( is_array( $raw ) ? $raw : array() );
	}

	/**
	 * Normalise a raw registry (pure).
	 *
	 * @param array $raw Raw entries.
	 * @return array<int,array>
	 */
	public static function normalise( array $raw ): array {
		$by_id = array();
		foreach ( $raw as $entry ) {
			if ( ! is_array( $entry ) || empty( $entry['plugin_id'] ) || empty( $entry['core_version'] ) ) {
				continue;
			}
			$entry += array(
				'menu_items'   => array(),
				'health_tests' => array(),
			);
			$id     = (string) $entry['plugin_id'];
			if ( isset( $by_id[ $id ] ) && version_compare( (string) $by_id[ $id ]['core_version'], (string) $entry['core_version'], '>=' ) ) {
				continue;
			}
			$by_id[ $id ] = $entry;
		}
		ksort( $by_id );
		return array_values( $by_id );
	}

	/**
	 * Maintenance cron hook names of the declared modules.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return string[]
	 */
	public static function maintenanceHooks( ProductDescriptor $d ): array {
		$hooks = array();
		foreach ( Modules::instantiate( $d ) as $module ) {
			$hooks = array_merge( $hooks, array_keys( $module->cronEvents( $d ) ) );
		}
		return array_values( array_unique( $hooks ) );
	}
}
