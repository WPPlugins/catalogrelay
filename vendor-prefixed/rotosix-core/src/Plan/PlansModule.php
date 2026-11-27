<?php
/**
 * Plans module (CORE-FR-004).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Plan;

use Rotosix\CatalogRelay\Vendor\Core\Exception\JobsUnavailable;
use Rotosix\CatalogRelay\Vendor\Core\Exception\PlanRejected;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\JobRegistry;
use Rotosix\CatalogRelay\Vendor\Core\Loader\EntryPointRegistry;
use Rotosix\CatalogRelay\Vendor\Core\Loader\ModuleInterface;
use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;
use Rotosix\CatalogRelay\Vendor\Core\Loader\RequestContext;

/**
 * Registers the built-in plan job types, the confirm/export entry points and the daily cleanup.
 */
final class PlansModule implements ModuleInterface {

	/**
	 * Module id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'plans';
	}

	/**
	 * Register job types (always) and hooks for the request context.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 */
	public function boot( ProductDescriptor $d ): void {
		JobRegistry::register( $d, new PlanBuildJob( $d ) );
		JobRegistry::register( $d, new PlanExecuteJob( $d ) );
		$is_cli = defined( 'WP_CLI' ) && WP_CLI;
		if ( RequestContext::cronMayRun() || is_admin() || $is_cli ) {
			add_action(
				PlanCleanup::hook( $d ),
				static function () use ( $d ) {
					PlanCleanup::run( $d );
				}
			);
		}
		if ( is_admin() || $is_cli ) {
			EntryPointRegistry::add(
				array(
					'type'         => 'admin_post',
					'name'         => $d->prefix . 'plan_confirm',
					'capability'   => $d->capability,
					'nonce_action' => $d->prefix . 'plan_confirm',
					'callback'     => static function () use ( $d ) {
						PlansModule::handleConfirm( $d );
					},
				)
			);
			EntryPointRegistry::add(
				array(
					'type'         => 'admin_post',
					'name'         => $d->prefix . 'plan_export',
					'capability'   => $d->capability,
					'nonce_action' => $d->prefix . 'plan_export',
					'callback'     => static function () use ( $d ) {
						$id = isset( $_REQUEST['plan_id'] ) ? absint( wp_unslash( $_REQUEST['plan_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified by EntryPointRegistry.
						PlanPreview::exportCsvFor( $d, $id );
						exit;
					},
				)
			);
		}
	}

	/**
	 * admin-post confirm handler (capability and nonce were checked by the registry).
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 */
	public static function handleConfirm( ProductDescriptor $d ): void {
		$id   = isset( $_REQUEST['plan_id'] ) ? absint( wp_unslash( $_REQUEST['plan_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$hash = isset( $_REQUEST['hash_seen'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['hash_seen'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$args = array( 'rotosix_plan' => $id );
		try {
			$args['rotosix_job'] = PlanExecutor::confirmFor( $d, $id, $hash );
		} catch ( PlanRejected $e ) {
			$args['rotosix_plan_error'] = $e->reason();
		} catch ( \Throwable $e ) { // E.g. JobsUnavailable: the plan is ready again, report instead of a fatal error page.
			$args['rotosix_plan_error'] = $e instanceof JobsUnavailable ? 'jobs_unavailable' : 'confirm_failed';
		}
		$back = wp_get_referer();
		wp_safe_redirect( add_query_arg( $args, $back ? $back : admin_url() ) );
		exit;
	}

	/**
	 * No menu items (products render their own plan pages with PlanPreview).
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
	 * Cron events.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return array
	 */
	public function cronEvents( ProductDescriptor $d ): array {
		return array( PlanCleanup::hook( $d ) => 'daily' );
	}
}
