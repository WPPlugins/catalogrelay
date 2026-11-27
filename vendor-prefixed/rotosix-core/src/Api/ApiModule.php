<?php
/**
 * REST scaffolding (CORE-FR-007).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Api;

use Rotosix\CatalogRelay\Vendor\Core\Loader\ModuleInterface;
use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;

/**
 * Registers the `{slug}/v1` REST routes of the declared modules (see RestRegistrar) on rest_api_init.
 */
final class ApiModule implements ModuleInterface {

	/**
	 * Module id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'api';
	}

	/**
	 * Hook the route registration (nothing else runs until a REST request arrives).
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 */
	public function boot( ProductDescriptor $d ): void {
		RestRegistrar::hook( $d );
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
