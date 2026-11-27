<?php
/**
 * Log module (CORE-FR-002).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Log;

use Rotosix\CatalogRelay\Vendor\Core\Loader\EntryPointRegistry;
use Rotosix\CatalogRelay\Vendor\Core\Loader\ModuleInterface;
use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;
use Rotosix\CatalogRelay\Vendor\Core\Loader\RequestContext;

/**
 * Registers cron cleanup, privacy bridge, log page export; contributes the log menu item and health test.
 */
final class LogModule implements ModuleInterface {

	/**
	 * Module id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'log';
	}

	/**
	 * Slug of the log admin page (computed here so the page class is not loaded just to register the menu).
	 *
	 * @param ProductDescriptor $d Product.
	 * @return string
	 */
	public static function pageSlug( ProductDescriptor $d ): string {
		return $d->slug . '-log';
	}

	/**
	 * Register context-specific hooks.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 */
	public function boot( ProductDescriptor $d ): void {
		$is_cli = defined( 'WP_CLI' ) && WP_CLI;
		if ( RequestContext::cronMayRun() || is_admin() || $is_cli ) {
			add_action(
				LogMaintenance::hook( $d ),
				static function () use ( $d ) {
					LogMaintenance::cleanup( $d );
				}
			);
			add_action(
				LogMaintenance::continueHook( $d ),
				static function () use ( $d ) {
					LogMaintenance::resume( $d );
				}
			);
		}
		if ( is_admin() || $is_cli ) {
			PrivacyBridge::register( $d );
			EntryPointRegistry::add(
				array(
					'type'         => 'admin_post',
					'name'         => $d->prefix . 'export_log',
					'capability'   => $d->capability,
					'nonce_action' => $d->prefix . 'export_log',
					'callback'     => static function () use ( $d ) {
						LogPage::export( $d );
					},
				)
			);
		}
	}

	/**
	 * Menu items.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return array
	 */
	public function menuItems( ProductDescriptor $d ): array {
		if ( empty( $d->logPage ) ) {
			return array();
		}
		return array(
			array(
				'slug'       => self::pageSlug( $d ),
				'title'      => static function () use ( $d ) {
					/* translators: %s: product name */
					return sprintf( __( '%s log', 'catalogrelay' ), $d->displayName() );
				},
				'capability' => $d->capability,
				'render'     => static function () use ( $d ) {
					LogPage::render( $d );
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
		return array(
			array(
				'id'       => 'log',
				'label'    => static function () use ( $d ) {
					/* translators: %s: product name */
					return sprintf( __( '%s activity log', 'catalogrelay' ), $d->displayName() );
				},
				'callback' => static function () use ( $d ) {
					return LogHealth::siteHealthResult( $d );
				},
			),
		);
	}

	/**
	 * Cron events: the daily cleanup and its on-demand follow-up.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return array
	 */
	public function cronEvents( ProductDescriptor $d ): array {
		return array(
			LogMaintenance::hook( $d )         => 'daily',
			LogMaintenance::continueHook( $d ) => '',
		);
	}
}
