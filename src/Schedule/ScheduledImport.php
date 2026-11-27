<?php
/**
 * Scheduled imports (P09-FR-017, minimal engine).
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Schedule;

use Rotosix\CatalogRelay\Files\FileStore;
use Rotosix\CatalogRelay\Files\IncomingDir;
use Rotosix\CatalogRelay\Files\UploadException;
use Rotosix\CatalogRelay\Files\UploadService;
use Rotosix\CatalogRelay\Images\SafeFetcher;
use Rotosix\CatalogRelay\Job\JobFactory;
use Rotosix\CatalogRelay\Job\JobRefused;
use Rotosix\CatalogRelay\Mapping\AutoMapper;
use Rotosix\CatalogRelay\Mapping\TemplateStore;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\Job;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\JobStore;
use Rotosix\CatalogRelay\Vendor\Core\Loader\Container;
use Rotosix\CatalogRelay\Vendor\Core\Log\Logger;
use Rotosix\CatalogRelay\Vendor\Core\Notify\AlertDispatcher;
use Rotosix\CatalogRelay\Vendor\Core\Notify\NoticeCenter;

/**
 * Engine only (the Pro management screen is not part of the free MVP): a schedule is {id, source: url|incoming, location,
 * every_hours, options}. An Action Scheduler recurring action runs it: environment gate first (paused with a notice outside
 * production), then the download (public hosts only, SafeFetcher), then "content unchanged" detection by sha256, then a normal
 * import job with the saved template. A failed download raises an alert and does not affect the next run. A run is skipped
 * while the schedule's last import has not ended, and content whose import failed or was cancelled is imported again.
 */
final class ScheduledImport {

	const OPTION = 'catalogrelay_schedules';
	const HOOK   = 'catalogrelay_scheduled_run';
	const GROUP  = 'catalogrelay';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function hook(): void {
		add_action(
			self::HOOK,
			static function ( $id ) {
				self::run( (string) $id );
			}
		);
	}

	/**
	 * Remove the recurring actions (deactivation): Action Scheduler fails an action whose callback is missing and stops
	 * repeating one that failed five times in a row, so a schedule would be lost for good. heal() registers them again.
	 *
	 * @return void
	 */
	public static function unschedule(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, null, self::GROUP ); // null = any arguments.
		}
	}

	/**
	 * Self-heal: register the recurring action of every stored schedule that has none (after a deactivation, or when Action
	 * Scheduler stopped repeating it). A paused schedule stays paused: its run returns before anything is fetched.
	 *
	 * @return void
	 */
	public static function heal(): void {
		if ( ! function_exists( 'as_has_scheduled_action' ) || ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}
		foreach ( (array) get_option( self::OPTION, array() ) as $id => $s ) {
			$id = (string) $id; // An id of digits is an integer key of the stored array; the action args hold the string.
			if ( ! is_array( $s ) || as_has_scheduled_action( self::HOOK, array( $id ), self::GROUP ) ) {
				continue;
			}
			$every = max( 1, min( 168, (int) ( $s['every_hours'] ?? 12 ) ) );
			// Not $unique, as in save().
			as_schedule_recurring_action( time() + 60, $every * HOUR_IN_SECONDS, self::HOOK, array( $id ), self::GROUP, false );
		}
	}

	/**
	 * Save a schedule and register its recurring action.
	 *
	 * @param array $def id, source (url|incoming), location, every_hours (1-168), options.
	 * @return array The stored schedule.
	 * @throws JobRefused When the location is refused (private address, unknown file, no template).
	 */
	public static function save( array $def ): array {
		$id     = sanitize_key( (string) ( $def['id'] ?? 'default' ) );
		$source = 'incoming' === ( $def['source'] ?? '' ) ? 'incoming' : 'url';
		$loc    = trim( (string) ( $def['location'] ?? '' ) );
		if ( 'url' === $source ) {
			$check = SafeFetcher::validate( $loc );
			if ( '' !== $check['code'] ) {
				throw new JobRefused( 'url_refused', __( 'This URL cannot be used: only public http and https addresses on the standard ports are allowed.', 'catalogrelay' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the message is returned as JSON or escaped on render, never echoed raw.
			}
		} elseif ( null === IncomingDir::resolve( $loc ) ) {
			throw new JobRefused( 'file_missing', __( 'That file is not in the incoming directory.', 'catalogrelay' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the message is returned as JSON or escaped on render, never echoed raw.
		}
		if ( ! TemplateStore::get() ) {
			throw new JobRefused( 'no_template', __( 'Save a mapping template first: scheduled imports use it.', 'catalogrelay' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the message is returned as JSON or escaped on render, never echoed raw.
		}
		$all        = (array) get_option( self::OPTION, array() );
		$every      = max( 1, min( 168, (int) ( $def['every_hours'] ?? 12 ) ) );
		$old        = (array) ( $all[ $id ] ?? array() );
		$all[ $id ] = array(
			'id'          => $id,
			'source'      => $source,
			'location'    => $loc,
			'every_hours' => $every,
			'options'     => (array) ( $def['options'] ?? array() ),
			'last_hash'   => (string) ( $old['last_hash'] ?? '' ),
			'state'       => 'scheduled',
			'paused'      => false,
		);
		update_option( self::OPTION, $all, false );
		if ( function_exists( 'as_unschedule_all_actions' ) && function_exists( 'as_schedule_recurring_action' ) ) {
			as_unschedule_all_actions( self::HOOK, array( $id ), self::GROUP );
			// Not $unique: before Action Scheduler 4.0 it ignores the args, so another schedule's action would drop this one.
			as_schedule_recurring_action( time() + 60, $every * HOUR_IN_SECONDS, self::HOOK, array( $id ), self::GROUP, false );
		}
		return $all[ $id ];
	}

	/**
	 * Run a schedule.
	 *
	 * @param string $id Schedule id.
	 * @return string Outcome: paused_env|paused_confirm|busy|unchanged|started|failed|missing.
	 */
	public static function run( string $id ): string {
		$all = (array) get_option( self::OPTION, array() );
		if ( empty( $all[ $id ] ) ) {
			return 'missing';
		}
		$s    = $all[ $id ];
		$gate = EnvGate::check();
		if ( ! $gate['allowed'] ) {
			self::mark(
				$id,
				array(
					'state'    => 'paused_env',
					'paused'   => true,
					'last_run' => gmdate( 'Y-m-d H:i:s' ),
				)
			);
			Logger::log(
				Logger::INFO,
				'schedule.paused_environment',
				array(
					'object_type' => 'schedule',
					'object_id'   => $id,
					'context'     => array(
						'env'    => $gate['state'],
						'source' => $gate['source'],
					),
				)
			);
			$message = __( 'Scheduled imports are paused because this does not look like the production site (staging environment paused).', 'catalogrelay' );
			if ( 'rotosix_env_state' === $gate['source'] && 'unconfirmed' === $gate['state'] ) {
				// A staging guard (SafeStep) answers, and it has not been told that this is the production site.
				$message .= ' ' . __( 'The staging guard has not been told that this is the production site. If it is the live shop, open the SafeStep page, choose "This is the new production site", then resume the schedules here.', 'catalogrelay' );
			}
			NoticeCenter::raise( 'schedule_paused', 'warning', $message );
			return 'paused_env';
		}
		if ( ! empty( $s['paused'] ) ) {
			return 'paused_confirm'; // The environment is production again, but a person has to confirm the resume.
		}
		if ( ! array_filter( array_column( array_filter( $all, 'is_array' ), 'paused' ) ) ) {
			NoticeCenter::resolve( 'schedule_paused' ); // The notice is shared: only once no schedule waits for a confirmation.
		}
		// At most one import per schedule: the queue would grow by one import per run while each takes longer than the interval.
		$last = (int) ( $s['last_job'] ?? 0 );
		$prev = $last > 0 ? JobStore::find( Container::requireCurrent(), $last ) : null;
		if ( $prev && ! $prev->isTerminal() ) {
			self::mark(
				$id,
				array(
					'state'    => 'busy',
					'last_run' => gmdate( 'Y-m-d H:i:s' ),
				)
			);
			Logger::log(
				Logger::INFO,
				'schedule.busy',
				array(
					'object_type' => 'schedule',
					'object_id'   => $id,
					'context'     => array( 'job' => $last ),
				)
			);
			return 'busy';
		}
		$tmp = null;
		try {
			$tmp  = self::fetch( $s );
			$hash = hash_file( 'sha256', $tmp );
			// Content whose import failed or was cancelled was not imported: it is tried again.
			if ( (string) ( $s['last_hash'] ?? '' ) === $hash && ! ( $prev && in_array( $prev->status, array( Job::FAILED, Job::CANCELLED ), true ) ) ) {
				self::mark(
					$id,
					array(
						'state'    => 'unchanged',
						'last_run' => gmdate( 'Y-m-d H:i:s' ),
					)
				);
				Logger::log(
					Logger::INFO,
					'schedule.unchanged',
					array(
						'object_type' => 'schedule',
						'object_id'   => $id,
					)
				);
				return 'unchanged';
			}
			$info = UploadService::create( $tmp, 'scheduled-' . $id . '.csv', array(), 'schedule' );
			$map  = AutoMapper::applyTemplate( (array) $info['header'], (array) TemplateStore::get() );
			if ( $map['missing'] ) {
				// FR-002 AC3: a column of the template that the feed no longer has is reported, not skipped silently (the
				// run fails with its alert and the same content is tried again at the next run).
				FileStore::delete( (string) $info['upload_ref'] );
				/* translators: %s: column names */
				throw new JobRefused( 'columns_missing', sprintf( __( 'Columns of the saved template are missing in the file: %s.', 'catalogrelay' ), implode( ', ', array_column( $map['missing'], 'header' ) ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the message is returned as JSON or escaped on render, never echoed raw.
			}
			$job = JobFactory::createImport(
				array(
					'upload_ref'   => $info['upload_ref'],
					'mapping'      => $map['map'],
					'options'      => (array) $s['options'],
					'require_plan' => false,
				)
			);
			self::mark(
				$id,
				array(
					'state'     => 'started',
					'last_hash' => $hash,
					'last_job'  => $job['job_id'],
					'last_run'  => gmdate( 'Y-m-d H:i:s' ),
				)
			);
			return 'started';
		} catch ( \Throwable $e ) {
			self::mark(
				$id,
				array(
					'state'    => 'failed',
					'last_run' => gmdate( 'Y-m-d H:i:s' ),
				)
			);
			AlertDispatcher::send(
				'schedule_failed_' . $id,
				'error',
				array(
					'subject' => __( 'A scheduled import failed', 'catalogrelay' ),
					// The plugin's own refusals are translated; anything else (a database error, a PHP error) stays in the log.
					'message' => $e instanceof JobRefused || $e instanceof UploadException ? $e->getMessage() : __( 'The scheduled import could not be started. The details are in the CatalogRelay log.', 'catalogrelay' ),
				)
			);
			Logger::log(
				Logger::ERROR,
				'schedule.failed',
				array(
					'object_type' => 'schedule',
					'object_id'   => $id,
					'context'     => array(
						'error'   => get_class( $e ),
						'message' => $e->getMessage(),
					),
				)
			);
			return 'failed';
		} finally {
			if ( $tmp && is_file( $tmp ) ) {
				wp_delete_file( $tmp );
			}
		}
	}

	/**
	 * Get the file of a schedule into a temporary file.
	 *
	 * @param array $s Schedule.
	 * @return string Path.
	 * @throws JobRefused When the file cannot be fetched.
	 */
	private static function fetch( array $s ): string {
		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php'; // Not loaded in WP-Cron, where Action Scheduler runs.
		}
		$tmp = wp_tempnam( 'catalogrelay-sched' );
		try {
			if ( 'incoming' === $s['source'] ) {
				$path = IncomingDir::resolve( (string) $s['location'] );
				$copy = null === $path ? 'missing' : UploadService::copyFrom( $path, $tmp, true );
				if ( 'changing' === $copy ) {
					throw new JobRefused( 'file_changing', __( 'The scheduled file was still being written.', 'catalogrelay' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the message is sent as an alert or logged, never echoed raw.
				}
				if ( '' !== $copy ) {
					throw new JobRefused( 'file_missing', __( 'The scheduled file is missing.', 'catalogrelay' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the message is sent as an alert or logged, never echoed raw.
				}
				return $tmp;
			}
			// Streamed into the file: a feed over the feed limit fails the run instead of importing its beginning.
			$got = ( new SafeFetcher() )->download( (string) $s['location'], false, $tmp );
			if ( empty( $got['ok'] ) ) {
				/* translators: %s: error code and detail */
				throw new JobRefused( 'feed_failed', sprintf( __( 'The feed could not be downloaded (%s).', 'catalogrelay' ), $got['code'] . ( $got['detail'] ? ' ' . $got['detail'] : '' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the message is returned as JSON or escaped on render, never echoed raw.
			}
			return $tmp;
		} catch ( \Throwable $e ) {
			if ( $tmp && is_file( $tmp ) ) {
				wp_delete_file( $tmp );
			}
			throw $e;
		}
	}

	/**
	 * Update stored fields of a schedule.
	 *
	 * @param string $id     Schedule.
	 * @param array  $values Values.
	 * @return void
	 */
	private static function mark( string $id, array $values ): void {
		$all = (array) get_option( self::OPTION, array() );
		if ( isset( $all[ $id ] ) ) {
			$all[ $id ] = array_merge( $all[ $id ], $values );
			update_option( self::OPTION, $all, false );
		}
	}

	/**
	 * Remember that the user confirmed a paused schedule (manual resume).
	 *
	 * @param string $id Schedule.
	 * @return void
	 */
	public static function confirmResume( string $id ): void {
		self::mark(
			$id,
			array(
				'state'  => 'scheduled',
				'paused' => false,
			)
		);
	}
}
