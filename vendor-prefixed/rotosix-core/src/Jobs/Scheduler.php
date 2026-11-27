<?php
/**
 * Scheduling facade.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Jobs;

use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;

/**
 * Names the AS hook/group of a product and routes calls to the active driver.
 */
final class Scheduler {

	/**
	 * Injected driver (tests only).
	 *
	 * @var SchedulerDriverInterface|null
	 */
	private static $override = null;

	/**
	 * Replace the driver. Honoured only when ROTOSIX_TESTING is defined.
	 *
	 * @param SchedulerDriverInterface|null $driver Driver or null to restore the default.
	 * @return void
	 */
	public static function useDriver( ?SchedulerDriverInterface $driver ): void {
		self::$override = ( defined( 'ROTOSIX_TESTING' ) && ROTOSIX_TESTING ) ? $driver : null;
	}

	/**
	 * Active driver.
	 *
	 * @return SchedulerDriverInterface
	 */
	public static function driver(): SchedulerDriverInterface {
		return self::$override ? self::$override : new ActionSchedulerDriver();
	}

	/**
	 * AS hook name.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return string
	 */
	public static function hook( ProductDescriptor $d ): string {
		return $d->prefix . 'job_run';
	}

	/**
	 * AS group name.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return string
	 */
	public static function group( ProductDescriptor $d ): string {
		return $d->prefix . 'jobs';
	}

	/**
	 * Availability: '' or no_as|as_too_old|not_ready.
	 *
	 * @return string
	 */
	public static function status(): string {
		return self::driver()->status();
	}

	/**
	 * Queue a chunk run as soon as possible, unless one of the job is already pending and due. Never throws.
	 *
	 * @param ProductDescriptor $d     Product.
	 * @param int               $jobId Job.
	 * @return bool Whether the scheduler accepted (or already had) the action.
	 */
	public static function enqueue( ProductDescriptor $d, int $jobId ): bool {
		return self::queue( $d, $jobId, 0 );
	}

	/**
	 * Queue a chunk run at a time, unless one of the job is already pending by then. Never throws.
	 *
	 * @param ProductDescriptor $d     Product.
	 * @param int               $jobId Job.
	 * @param int               $at    Unix time.
	 * @return bool Whether the scheduler accepted (or already had) the action.
	 */
	public static function enqueueAt( ProductDescriptor $d, int $jobId, int $at ): bool {
		return self::queue( $d, $jobId, $at );
	}

	/**
	 * At most one not yet started action per job. Action Scheduler's own $unique is not used: its database store also
	 * counts the running action, so a chunk could never queue the next one from inside its own action, and before
	 * Action Scheduler 4.0 it ignores the args, so one job's action would block every other job of the product.
	 *
	 * @param ProductDescriptor $d     Product.
	 * @param int               $jobId Job.
	 * @param int               $at    Unix time, 0 = as soon as possible.
	 * @return bool
	 */
	private static function queue( ProductDescriptor $d, int $jobId, int $at ): bool {
		try {
			$driver = self::driver();
			if ( '' !== $driver->status() ) {
				return false;
			}
			$hook  = self::hook( $d );
			$args  = array( $jobId );
			$group = self::group( $d );
			if ( $driver->pendingBy( $hook, $args, $group, $at > 0 ? $at : time() ) ) {
				return true;
			}
			$id = $at > 0 ? $driver->scheduleSingle( $at, $hook, $args, $group, false ) : $driver->enqueueAsync( $hook, $args, $group, false );
			return $id > 0;
		} catch ( \Throwable $e ) {
			return false;
		}
	}
}
