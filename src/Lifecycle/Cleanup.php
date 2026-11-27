<?php
/**
 * Retention cleanup (P09-NFR-006, NFR-012).
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Lifecycle;

use Rotosix\CatalogRelay\Files\FileStore;
use Rotosix\CatalogRelay\Job\ImportJobType;
use Rotosix\CatalogRelay\Job\RetryJobType;
use Rotosix\CatalogRelay\Plugin;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\Job;

/**
 * A daily WP-Cron event (not Action Scheduler: an environment guard that pauses Action Scheduler must not stop
 * the deletion of customer files) deletes expired files, orphan uploads, old row logs and old job summaries, at most 1000
 * items per run; when more is left a single follow-up event is scheduled. The file of an import that has not ended
 * (queued, running, paused, needing attention) is kept until it ends; a saved failed-rows CSV lives as long as the row log.
 * Row logs and summaries are kept while their job has not ended and for their retention period after its end (also the
 * rows of an import whose retry reads them). An import or retry whose process died before its end-of-job work is finished
 * first (ImportJobType::finishLost(), only while WooCommerce runs: it writes products). The event keeps running without
 * WooCommerce.
 */
final class Cleanup {

	const CRON          = 'catalogrelay_cleanup';
	const CRON_CONTINUE = 'catalogrelay_cleanup_continue';
	const LIMIT         = 1000;

	/**
	 * Schedule the daily event.
	 *
	 * @return void
	 */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
		}
	}

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function hook(): void {
		$run = static function () {
			self::run();
		};
		add_action( self::CRON, $run );
		add_action( self::CRON_CONTINUE, $run );
		// Self-heal (sites other than the activating one, lost events) in the requests where the library heals its own events.
		if ( is_admin() ) {
			add_action( 'admin_init', array( self::class, 'schedule' ) );
		} elseif ( wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			add_action( 'init', array( self::class, 'schedule' ) );
		}
		// Contract hook: lets a staging guard keep these maintenance events running.
		add_filter(
			ROTOSIX_HOOK_MAINTENANCE_HOOKS,
			static function ( $hooks ) {
				$hooks   = is_array( $hooks ) ? $hooks : array();
				$hooks[] = self::CRON;
				$hooks[] = self::CRON_CONTINUE;
				return array_values( array_unique( $hooks ) );
			}
		);
	}

	/**
	 * One cleanup pass.
	 *
	 * @return array {files, orphans, reports, rows, summaries, more}
	 */
	public static function run(): array {
		$budget = self::LIMIT;
		$out    = array(
			'files'     => 0,
			'orphans'   => 0,
			'reports'   => 0,
			'rows'      => 0,
			'summaries' => 0,
			'more'      => false,
		);
		$days   = max( 1, (int) apply_filters( 'catalogrelay_file_retention_days', 7 ) );
		$now    = time();
		if ( Plugin::wooReady() ) {
			ImportJobType::finishLost(); // Before the files go: the failed-rows CSV of such a job is read from its file.
		}
		foreach ( FileStore::all() as $ref => $mtime ) {
			if ( $budget <= 0 ) {
				$out['more'] = true;
				break;
			}
			$meta    = FileStore::meta( $ref );
			$created = $meta && ! empty( $meta['created'] ) ? (int) strtotime( $meta['created'] . ' UTC' ) : $mtime;
			if ( $created >= $now - DAY_IN_SECONDS || self::referenced( $ref, true ) ) {
				continue; // Still in the wizard, or a job that has not ended reads it.
			}
			if ( $created < $now - $days * DAY_IN_SECONDS ) {
				FileStore::delete( $ref );
				++$out['files'];
				--$budget;
			} elseif ( $created < $now - DAY_IN_SECONDS && ! self::referenced( $ref ) ) {
				FileStore::delete( $ref );
				++$out['orphans'];
				--$budget;
			}
		}
		$rows_days = max( 1, (int) apply_filters( 'catalogrelay_rows_retention_days', 30 ) ); // 0 would delete them as a job ends.
		$sum_days  = max( 1, (int) apply_filters( 'catalogrelay_summary_retention_days', 90 ) );
		foreach ( FileStore::reports() as $file => $mtime ) {
			if ( $budget <= 0 ) {
				$out['more'] = true;
				break;
			}
			if ( $mtime < $now - $rows_days * DAY_IN_SECONDS ) {
				wp_delete_file( $file );
				++$out['reports'];
				--$budget;
			}
		}
		if ( $budget > 0 ) {
			$n           = self::deleteRows( "status <> 'job'", gmdate( 'Y-m-d H:i:s', $now - $rows_days * DAY_IN_SECONDS ), $budget );
			$out['rows'] = $n;
			$out['more'] = $out['more'] || $n >= $budget;
			$budget     -= $n;
		}
		if ( $budget > 0 ) {
			$n                = self::deleteRows( "status = 'job'", gmdate( 'Y-m-d H:i:s', $now - $sum_days * DAY_IN_SECONDS ), $budget );
			$out['summaries'] = $n;
			$out['more']      = $out['more'] || $n >= $budget;
		}
		if ( $out['more'] && ! wp_next_scheduled( self::CRON_CONTINUE ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::CRON_CONTINUE );
		}
		return $out;
	}

	/**
	 * Delete row-log rows older than a cutoff, except those of a job that has not ended or ended after the cutoff, and those
	 * of an import with such a retry (a retry reads and resolves the import's failed rows).
	 *
	 * @param string $status SQL condition on the status (a constant of this class's callers).
	 * @param string $cutoff UTC datetime.
	 * @param int    $limit  Rows at most.
	 * @return int Rows deleted.
	 */
	private static function deleteRows( string $status, string $cutoff, int $limit ): int {
		global $wpdb;
		$ended = Job::TERMINAL;
		$live  = $wpdb->prepare( 'status NOT IN (%s, %s, %s, %s) OR finished_at >= %s', $ended[0], $ended[1], $ended[2], $ended[3], $cutoff );
		$keep  = array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$wpdb->prefix}catalogrelay_jobs WHERE {$live}" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- table name from the prefix, condition prepared above.
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT params_json FROM {$wpdb->prefix}catalogrelay_jobs WHERE job_type = %s AND ({$live})", RetryJobType::TYPE ) ) as $json ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- table name from the prefix, condition prepared above.
			$params = json_decode( (string) $json, true );
			$keep[] = is_array( $params ) ? (int) ( $params['retry_of'] ?? 0 ) : 0;
		}
		$keep = array_values( array_unique( array_filter( $keep ) ) );
		$not  = $keep ? ' AND job_id NOT IN (' . implode( ', ', $keep ) . ')' : ''; // Integers.
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE {$status} AND created_at < %s{$not} LIMIT %d", Schema::table(), $cutoff, $limit ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed condition and a list of integers.
	}

	/**
	 * Whether any job (or any job that has not ended) refers to a file reference.
	 *
	 * @param string $ref     Reference.
	 * @param bool   $running Only jobs that have not ended.
	 * @return bool
	 */
	private static function referenced( string $ref, bool $running = false ): bool {
		global $wpdb;
		$like = '%' . $wpdb->esc_like( $ref ) . '%';
		if ( $running ) {
			$ended = Job::TERMINAL;
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}catalogrelay_jobs WHERE params_json LIKE %s AND status NOT IN (%s, %s, %s, %s)", $like, $ended[0], $ended[1], $ended[2], $ended[3] ) ) > 0; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from the prefix.
		}
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}catalogrelay_jobs WHERE params_json LIKE %s", $like ) ) > 0; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from the prefix.
	}
}
