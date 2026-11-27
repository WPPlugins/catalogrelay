<?php
/**
 * Action Scheduler driver (WooCommerce's bundled copy only).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Jobs;

/**
 * The library never ships a second Action Scheduler: it uses whatever copy WordPress already loaded (WooCommerce's).
 */
final class ActionSchedulerDriver implements SchedulerDriverInterface {

	/**
	 * Oldest Action Scheduler with as_has_scheduled_action() and queries on several statuses (changelog 3.3.0). Its
	 * $unique (3.5.0, in the signatures since 3.6.0) is not relied on.
	 */
	const MIN_VERSION = '3.3.0';

	/**
	 * Availability.
	 *
	 * @return string
	 */
	public function status(): string {
		if ( ! function_exists( 'as_enqueue_async_action' ) || ! class_exists( 'ActionScheduler' ) ) {
			return 'no_as';
		}
		if ( class_exists( 'ActionScheduler_Versions' ) ) {
			$version = \ActionScheduler_Versions::instance()->latest_version();
			if ( is_string( $version ) && version_compare( $version, self::MIN_VERSION, '<' ) ) {
				return 'as_too_old';
			}
		}
		if ( ! \ActionScheduler::is_initialized() ) {
			return 'not_ready';
		}
		return '';
	}

	/**
	 * Enqueue async.
	 *
	 * @param string $hook   Hook.
	 * @param array  $args   Args.
	 * @param string $group  Group.
	 * @param bool   $unique Unique.
	 * @return int
	 */
	public function enqueueAsync( string $hook, array $args, string $group, bool $unique ): int {
		return function_exists( 'as_enqueue_async_action' ) ? (int) as_enqueue_async_action( $hook, $args, $group, $unique ) : 0;
	}

	/**
	 * Schedule single.
	 *
	 * @param int    $timestamp Time.
	 * @param string $hook      Hook.
	 * @param array  $args      Args.
	 * @param string $group     Group.
	 * @param bool   $unique    Unique.
	 * @return int
	 */
	public function scheduleSingle( int $timestamp, string $hook, array $args, string $group, bool $unique ): int {
		return function_exists( 'as_schedule_single_action' ) ? (int) as_schedule_single_action( $timestamp, $hook, $args, $group, $unique ) : 0;
	}

	/**
	 * Pending check.
	 *
	 * @param string $hook  Hook.
	 * @param array  $args  Args.
	 * @param string $group Group.
	 * @return bool
	 */
	public function hasPending( string $hook, array $args, string $group ): bool {
		return function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( $hook, $args, $group );
	}

	/**
	 * Pending (not started) action with these args due by a time.
	 *
	 * @param string $hook  Hook.
	 * @param array  $args  Args.
	 * @param string $group Group.
	 * @param int    $by    Unix time.
	 * @return bool
	 */
	public function pendingBy( string $hook, array $args, string $group, int $by ): bool {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return false;
		}
		$ids = as_get_scheduled_actions(
			array(
				'hook'         => $hook,
				'args'         => $args,
				'group'        => $group,
				'status'       => 'pending', // ActionScheduler_Store::STATUS_PENDING (not started yet).
				'date'         => $by,
				'date_compare' => '<=',
				'per_page'     => 1,
			),
			'ids'
		);
		return ! empty( $ids );
	}
}
