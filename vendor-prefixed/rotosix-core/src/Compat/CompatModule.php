<?php
/**
 * Compat module (CORE-FR-011).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Compat;

use Rotosix\CatalogRelay\Vendor\Core\Loader\ModuleInterface;
use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;

/**
 * Always loaded. On the front end it only registers a before_woocommerce_init callback.
 */
final class CompatModule implements ModuleInterface {

	/**
	 * Module id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'compat';
	}

	/**
	 * Hook the feature declaration.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 */
	public function boot( ProductDescriptor $d ): void {
		add_action(
			'before_woocommerce_init',
			static function () use ( $d ) {
				Declarations::declare( $d );
			}
		);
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
	 * Environment health test.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return array
	 */
	public function healthTests( ProductDescriptor $d ): array {
		return array(
			array(
				'id'       => 'environment',
				'label'    => static function () use ( $d ) {
					/* translators: %s: product name */
					return sprintf( __( '%s environment', 'catalogrelay' ), $d->displayName() );
				},
				'callback' => static function () use ( $d ) {
					return EnvCheck::siteHealthResult( $d );
				},
			),
		);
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
