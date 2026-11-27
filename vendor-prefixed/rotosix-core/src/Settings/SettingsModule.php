<?php
/**
 * Settings module (CORE-FR-001).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Settings;

use Rotosix\CatalogRelay\Vendor\Core\Lifecycle\ExportImport;
use Rotosix\CatalogRelay\Vendor\Core\Loader\EntryPointRegistry;
use Rotosix\CatalogRelay\Vendor\Core\Loader\ModuleInterface;
use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;

/**
 * Contributes the settings menu item; registers admin-post entry points only in admin context.
 */
final class SettingsModule implements ModuleInterface {

	/**
	 * Module id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'settings';
	}

	/**
	 * Register admin-only entry points.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 */
	public function boot( ProductDescriptor $d ): void {
		if ( ! is_admin() ) {
			return;
		}
		EntryPointRegistry::add(
			array(
				'type'         => 'admin_post',
				'name'         => SettingsShell::action( $d ),
				'capability'   => $d->capability,
				'nonce_action' => SettingsShell::action( $d ),
				'callback'     => static function () use ( $d ) {
					SettingsShell::saveEntry( $d );
				},
			)
		);
		EntryPointRegistry::add(
			array(
				'type'         => 'admin_post',
				'name'         => $d->prefix . 'settings_export',
				'capability'   => $d->capability,
				'nonce_action' => $d->prefix . 'settings_export',
				'callback'     => static function () use ( $d ) {
					ExportImport::downloadEntry( $d );
				},
			)
		);
		EntryPointRegistry::add(
			array(
				'type'         => 'admin_post',
				'name'         => $d->prefix . 'settings_import',
				'capability'   => $d->capability,
				'nonce_action' => $d->prefix . 'settings_import',
				'callback'     => static function () use ( $d ) {
					ExportImport::uploadEntry( $d );
				},
			)
		);
	}

	/**
	 * Menu items.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return array
	 */
	public function menuItems( ProductDescriptor $d ): array {
		return array(
			array(
				'slug'       => $d->slug,
				'title'      => static function () use ( $d ) {
					return SettingsShell::text( $d->settings['menu_title'] ?? null, $d->displayName() );
				},
				'capability' => $d->capability,
				'render'     => static function () use ( $d ) {
					SettingsShell::render( $d );
				},
			),
		);
	}

	/**
	 * Site Health tests.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return array
	 */
	public function healthTests( ProductDescriptor $d ): array {
		return array();
	}

	/**
	 * Cron events.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return array
	 */
	public function cronEvents( ProductDescriptor $d ): array {
		return array();
	}
}
