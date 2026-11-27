<?php
/**
 * Memory threshold for job chunks (AC-003-5).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Jobs;

use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;

/**
 * 80% of the memory ceiling by default; the filter {prefix}core_job_memory_limit (bytes) lets products and tests change it.
 * The ceiling is PHP's memory_limit, the limit PHP really enforces: WordPress has already raised it to WP_MEMORY_LIMIT (or
 * more) where the host allows that, and where the host locks it lower WP_MEMORY_LIMIT is never reached; with
 * memory_limit = -1 there is no ceiling.
 */
final class MemoryGuard {

	/**
	 * Products of which a job left this process because of memory (prefix => true).
	 *
	 * @var array<string,bool>
	 */
	private static $exited = array();

	/**
	 * Threshold in bytes.
	 *
	 * @param ProductDescriptor $d   Product.
	 * @param Job               $job Job.
	 * @return int
	 */
	public static function limit( ProductDescriptor $d, Job $job ): int {
		$ceiling = self::ceiling();
		$default = $ceiling <= 0 ? PHP_INT_MAX : (int) ( $ceiling * 0.8 );
		return (int) apply_filters( $d->prefix . 'core_job_memory_limit', $default, $job );
	}

	/**
	 * The memory ceiling: PHP's memory_limit in bytes, 0 when there is none (-1).
	 *
	 * @return int
	 */
	public static function ceiling(): int {
		return max( 0, (int) wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) ) );
	}

	/**
	 * Whether the threshold is exceeded, after trying to free memory once.
	 *
	 * @param int $limit Threshold in bytes.
	 * @return bool
	 */
	public static function exceeded( int $limit ): bool {
		if ( memory_get_usage() < $limit ) {
			return false;
		}
		global $wpdb;
		// WordPress defines wp_cache_flush_runtime() for every cache; an object cache without the feature makes it complain.
		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
		if ( isset( $wpdb ) ) {
			$wpdb->queries = array();
		}
		return memory_get_usage() >= $limit;
	}

	/**
	 * Remember that a job of the product left this process because of memory.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 */
	public static function noteExit( ProductDescriptor $d ): void {
		self::$exited[ $d->prefix ] = true;
	}

	/**
	 * Whether a job of the product already left this process because of memory. A long-lived worker (an Action Scheduler
	 * batch, `wp action-scheduler run`, CLI --wait) then starts later runs over the threshold, which says nothing about
	 * the item that would come next.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return bool
	 */
	public static function exitedBefore( ProductDescriptor $d ): bool {
		return isset( self::$exited[ $d->prefix ] );
	}

	/**
	 * Forget the process state (tests: a fresh process).
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$exited = array();
	}
}
