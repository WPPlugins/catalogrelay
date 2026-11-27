<?php
/**
 * Scheduler driver contract.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Jobs;

/**
 * What the engine needs from Action Scheduler. The production implementation wraps WooCommerce's copy; tests can inject a
 * recording double when ROTOSIX_TESTING is defined.
 */
interface SchedulerDriverInterface {

	/**
	 * Availability: '' when usable, otherwise no_as|as_too_old|not_ready.
	 *
	 * @return string
	 */
	public function status(): string;

	/**
	 * Enqueue an async action.
	 *
	 * @param string $hook   Hook.
	 * @param array  $args   Args.
	 * @param string $group  Group.
	 * @param bool   $unique Action Scheduler's own uniqueness (the library passes false and checks pendingBy() itself).
	 * @return int Action id, 0 when not enqueued.
	 */
	public function enqueueAsync( string $hook, array $args, string $group, bool $unique ): int;

	/**
	 * Schedule a single action at a time.
	 *
	 * @param int    $timestamp Unix time.
	 * @param string $hook      Hook.
	 * @param array  $args      Args.
	 * @param string $group     Group.
	 * @param bool   $unique    Unique flag.
	 * @return int
	 */
	public function scheduleSingle( int $timestamp, string $hook, array $args, string $group, bool $unique ): int;

	/**
	 * Whether a pending action exists.
	 *
	 * @param string $hook  Hook.
	 * @param array  $args  Args.
	 * @param string $group Group.
	 * @return bool
	 */
	public function hasPending( string $hook, array $args, string $group ): bool;

	/**
	 * Whether an action with exactly these args that has not started yet is due at or before a time. A running action
	 * does not count: a chunk that reschedules its job runs inside the job's own action.
	 *
	 * @param string $hook  Hook.
	 * @param array  $args  Args.
	 * @param string $group Group.
	 * @param int    $by    Unix time.
	 * @return bool
	 */
	public function pendingBy( string $hook, array $args, string $group, int $by ): bool;
}
