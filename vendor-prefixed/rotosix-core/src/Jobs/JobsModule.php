<?php
/**
 * Jobs module (CORE-FR-003).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Jobs;

use Rotosix\CatalogRelay\Vendor\Core\Loader\EntryPointRegistry;
use Rotosix\CatalogRelay\Vendor\Core\Loader\ModuleInterface;
use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;
use Rotosix\CatalogRelay\Vendor\Core\Loader\RequestContext;

/**
 * Registers the Action Scheduler callback, the watchdog and cleanup cron events and the admin entry points.
 * Front-end requests register nothing (cron, admin, AJAX and CLI requests run Action Scheduler), unless ALTERNATE_WP_CRON
 * lets any request run cron.
 */
final class JobsModule implements ModuleInterface {

	/**
	 * Prefixes whose custom cron interval was already registered.
	 *
	 * @var array<string,bool>
	 */
	private static $schedules = array();

	/**
	 * Module id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'jobs';
	}

	/**
	 * Register hooks for the request context.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 */
	public function boot( ProductDescriptor $d ): void {
		$is_cli = defined( 'WP_CLI' ) && WP_CLI;
		if ( RequestContext::cronMayRun() || is_admin() || $is_cli ) {
			self::registerSchedule( $d );
			add_action(
				Scheduler::hook( $d ),
				static function ( $job_id ) use ( $d ) {
					( new Engine( $d ) )->run( (int) $job_id );
				}
			);
			add_action(
				Watchdog::hook( $d ),
				static function () use ( $d ) {
					Watchdog::run( $d );
				}
			);
			add_action(
				JobsCleanup::hook( $d ),
				static function () use ( $d ) {
					JobsCleanup::run( $d );
				}
			);
			add_action(
				JobsCleanup::continueHook( $d ),
				static function () use ( $d ) {
					JobsCleanup::run( $d );
				}
			);
		}
		if ( is_admin() || $is_cli ) {
			EntryPointRegistry::add(
				array(
					'type'         => 'ajax',
					'name'         => $d->prefix . 'job_progress',
					'capability'   => $d->capability,
					'nonce_action' => $d->prefix . 'job_progress',
					'callback'     => static function () use ( $d ) {
						JobControl::ajaxProgress( $d );
					},
				)
			);
			EntryPointRegistry::add(
				array(
					'type'         => 'admin_post',
					'name'         => $d->prefix . 'job_control',
					'capability'   => $d->capability,
					'nonce_action' => $d->prefix . 'job_control',
					'callback'     => static function () use ( $d ) {
						JobControl::adminPost( $d );
					},
				)
			);
		}
	}

	/**
	 * Register the "{prefix}five_minutes" cron interval (idempotent).
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 */
	private static function registerSchedule( ProductDescriptor $d ): void {
		if ( isset( self::$schedules[ $d->prefix ] ) ) {
			return;
		}
		self::$schedules[ $d->prefix ] = true;
		add_filter(
			'cron_schedules', // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- the watchdog interval is fixed by the design (5 minutes).
			static function ( $schedules ) use ( $d ) {
				$schedules[ $d->prefix . 'five_minutes' ] = array(
					'interval' => 300,
					'display'  => 'Every five minutes',
				);
				return $schedules;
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
	 * No health tests (the Action Scheduler check is part of EnvCheck).
	 *
	 * @param ProductDescriptor $d Product.
	 * @return array
	 */
	public function healthTests( ProductDescriptor $d ): array {
		return array();
	}

	/**
	 * Cron events: the watchdog every five minutes, retention daily and its on-demand follow-up.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return array
	 */
	public function cronEvents( ProductDescriptor $d ): array {
		self::registerSchedule( $d );
		return array(
			Watchdog::hook( $d )            => $d->prefix . 'five_minutes',
			JobsCleanup::hook( $d )         => 'daily',
			JobsCleanup::continueHook( $d ) => '',
		);
	}
}
