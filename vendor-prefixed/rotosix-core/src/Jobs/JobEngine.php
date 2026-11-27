<?php
/**
 * Job engine facade (CORE-FR-003).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Jobs;

use Rotosix\CatalogRelay\Vendor\Core\Loader\Container;

/**
 * Static entry points of the batch engine for the product that owns this library copy.
 */
final class JobEngine {

	/**
	 * Register a job type (call at plugins_loaded, before Action Scheduler runs jobs).
	 *
	 * @param JobTypeInterface $type Type.
	 * @return void
	 */
	public static function registerType( JobTypeInterface $type ): void {
		JobRegistry::register( Container::requireCurrent(), $type );
	}

	/**
	 * Create and schedule a job.
	 *
	 * @param string $type   Job type id.
	 * @param array  $params Params.
	 * @param array  $opts   inline_s (int, default 0): advance inline in admin/CLI requests; creator (int): the user the job
	 *                       runs as, for a job that continues another one (default: the request's user, see Engine).
	 * @return int Job id.
	 * @throws \Rotosix\CatalogRelay\Vendor\Core\Exception\JobsUnavailable When Action Scheduler cannot be used.
	 */
	public static function enqueue( string $type, array $params, array $opts = array() ): int {
		return ( new Engine( Container::requireCurrent() ) )->enqueue( $type, $params, $opts );
	}

	/**
	 * Run one chunk (the Action Scheduler callback body; InlineDriver reuses it).
	 *
	 * @param int   $jobId Job id.
	 * @param array $opts  schedule (bool, default true).
	 * @return void
	 */
	public static function runChunk( int $jobId, array $opts = array() ): void {
		( new Engine( Container::requireCurrent() ) )->run( $jobId, $opts );
	}

	/**
	 * Pause (queued: at once; running: at the next block boundary).
	 *
	 * @param int $jobId Job.
	 * @return bool
	 */
	public static function pause( int $jobId ): bool {
		return ( new Engine( Container::requireCurrent() ) )->pause( $jobId );
	}

	/**
	 * Resume a paused job.
	 *
	 * @param int $jobId Job.
	 * @return bool
	 */
	public static function resume( int $jobId ): bool {
		return ( new Engine( Container::requireCurrent() ) )->resume( $jobId );
	}

	/**
	 * Cancel (already processed items are not rolled back).
	 *
	 * @param int $jobId Job.
	 * @return bool
	 */
	public static function cancel( int $jobId ): bool {
		return ( new Engine( Container::requireCurrent() ) )->cancel( $jobId );
	}

	/**
	 * Recover a stuck job (re-queue when its lease has expired).
	 *
	 * @param int $jobId Job.
	 * @return bool
	 */
	public static function recover( int $jobId ): bool {
		return ( new Engine( Container::requireCurrent() ) )->recover( $jobId );
	}

	/**
	 * Progress record for polling UIs.
	 *
	 * @param int $jobId Job.
	 * @return array|null
	 */
	public static function progress( int $jobId ): ?array {
		return JobProgressService::get( Container::requireCurrent(), $jobId );
	}
}
