<?php
/**
 * Notify module (CORE-FR-006).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Notify;

use Rotosix\CatalogRelay\Vendor\Core\Loader\EntryPointRegistry;
use Rotosix\CatalogRelay\Vendor\Core\Loader\ModuleInterface;
use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;
use Rotosix\CatalogRelay\Vendor\Core\Loader\RequestContext;

/**
 * Admin notices, the webhook retry event and the dismiss entry point. Site Health tests are contributed through
 * ProductDescriptor::$healthTests and wrapped by HealthCheck in Loader\SiteHealth. Alerts are sent by AlertDispatcher.
 * No promotional banners or upgrade slots exist anywhere in the library.
 */
final class NotifyModule implements ModuleInterface {

	/**
	 * Module id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'notify';
	}

	/**
	 * Register hooks for the request context.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 */
	public function boot( ProductDescriptor $d ): void {
		$is_cli = defined( 'WP_CLI' ) && WP_CLI;
		if ( RequestContext::cronMayRun() || $is_cli ) {
			add_action(
				WebhookQueue::hook( $d ),
				static function () use ( $d ) {
					WebhookQueue::retry( $d );
				}
			);
		}
		// The retry event is single and not in Activator's self-heal: recreate it while entries wait (like LifecycleModule).
		$heal = static function () use ( $d ) {
			WebhookQueue::heal( $d );
		};
		if ( is_admin() ) {
			add_action( 'admin_init', $heal );
		} elseif ( wp_doing_cron() || $is_cli ) {
			add_action( 'init', $heal );
		}
		if ( is_admin() ) {
			add_action(
				'admin_notices',
				static function () use ( $d ) {
					NoticeCenter::render( $d );
				}
			);
			EntryPointRegistry::add(
				array(
					'type'         => 'admin_post',
					'name'         => $d->prefix . 'dismiss_notice',
					'capability'   => $d->capability,
					'nonce_action' => $d->prefix . 'dismiss_notice',
					'callback'     => static function () use ( $d ) {
						NoticeCenter::handleDismiss( $d );
					},
				)
			);
		}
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
	 * No built-in tests (products declare theirs).
	 *
	 * @param ProductDescriptor $d Product.
	 * @return array
	 */
	public function healthTests( ProductDescriptor $d ): array {
		return array();
	}

	/**
	 * The webhook retry is a single event scheduled on demand.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return array
	 */
	public function cronEvents( ProductDescriptor $d ): array {
		return array( WebhookQueue::hook( $d ) => '' );
	}
}
