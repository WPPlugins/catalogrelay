<?php
/**
 * REST API catalogrelay/v1 (P09 design 3, NFR-005).
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Rest;

use Rotosix\CatalogRelay\Admin\Page;
use Rotosix\CatalogRelay\Admin\SampleCsv;
use Rotosix\CatalogRelay\Files\FileStore;
use Rotosix\CatalogRelay\Files\IncomingDir;
use Rotosix\CatalogRelay\Files\UploadException;
use Rotosix\CatalogRelay\Files\UploadService;
use Rotosix\CatalogRelay\Images\ImageQueue;
use Rotosix\CatalogRelay\Job\AsHealth;
use Rotosix\CatalogRelay\Job\DryRunJobType;
use Rotosix\CatalogRelay\Job\Finalizer;
use Rotosix\CatalogRelay\Job\ImportJobType;
use Rotosix\CatalogRelay\Job\JobFactory;
use Rotosix\CatalogRelay\Job\JobParams;
use Rotosix\CatalogRelay\Job\JobRefused;
use Rotosix\CatalogRelay\Job\JobRowsRepo;
use Rotosix\CatalogRelay\Job\RetryJobType;
use Rotosix\CatalogRelay\Job\RollbackInterrupted;
use Rotosix\CatalogRelay\Job\RollbackService;
use Rotosix\CatalogRelay\Job\StatusPresenter;
use Rotosix\CatalogRelay\Mapping\AutoMapper;
use Rotosix\CatalogRelay\Mapping\FieldRegistry;
use Rotosix\CatalogRelay\Mapping\TemplateStore;
use Rotosix\CatalogRelay\Pipeline\Messages;
use Rotosix\CatalogRelay\Pipeline\RowParser;
use Rotosix\CatalogRelay\Vendor\Core\Exception\BatchBusy;
use Rotosix\CatalogRelay\Vendor\Core\Exception\BatchNotRollbackable;
use Rotosix\CatalogRelay\Vendor\Core\Exception\JobsUnavailable;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\InlineDriver;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\Job;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\JobControl;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\JobStore;
use Rotosix\CatalogRelay\Vendor\Core\Ledger\RollbackJob;
use Rotosix\CatalogRelay\Vendor\Core\Loader\Container;
use Rotosix\CatalogRelay\Vendor\Core\Loader\EntryPointRegistry;
use Rotosix\CatalogRelay\Vendor\Core\Log\Logger;
use Rotosix\CatalogRelay\Vendor\Core\Plan\PlanPreview;

/**
 * Every route requires manage_woocommerce in its permission_callback, which runs before any callback code (and so before
 * a single byte of an upload is touched). Cookie authenticated requests need the wp_rest nonce; WordPress core rejects a
 * missing or wrong one before the permission callback is evaluated.
 */
final class Routes {

	const NS = 'catalogrelay/v1';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function hook(): void {
		add_action( 'rest_api_init', array( self::class, 'register' ) );
		add_filter( 'catalogrelay_core_job_progress', array( AsHealth::class, 'decorate' ), 10, 2 );
	}

	/**
	 * Permission check of every route.
	 *
	 * @return bool
	 */
	public static function permission(): bool {
		return current_user_can( 'manage_woocommerce' );
	}

	/**
	 * Register the routes.
	 *
	 * @return void
	 */
	public static function register(): void {
		$ref    = '(?P<ref>[a-f0-9]{32})';
		$id     = '(?P<id>\d+)';
		$routes = array(
			array( 'uploads', 'POST', 'upload' ),
			array( 'uploads/incoming', 'GET', 'incomingList' ),
			array( 'uploads/incoming', 'POST', 'incomingTake' ),
			array( 'uploads/' . $ref, 'GET', 'uploadInfo' ),
			array( 'uploads/' . $ref . '/reinterpret', 'POST', 'uploadReinterpret' ),
			array( 'uploads/' . $ref . '/mapping', 'GET', 'mapping' ),
			array( 'fields', 'GET', 'fields' ),
			array( 'download-nonce', 'GET', 'downloadNonce' ),
			array( 'templates', 'GET', 'templateGet' ),
			array( 'templates', 'PUT', 'templateSave' ),
			array( 'templates', 'DELETE', 'templateDelete' ),
			array( 'jobs', 'GET', 'jobs' ),
			array( 'jobs', 'POST', 'jobCreate' ),
			array( 'jobs/' . $id, 'GET', 'jobGet' ),
			array( 'jobs/' . $id . '/summary', 'GET', 'jobSummary' ),
			array( 'jobs/' . $id . '/rows', 'GET', 'jobRows' ),
			array( 'jobs/' . $id . '/(?P<action>pause|resume|cancel|recover)', 'POST', 'jobControl' ),
			array( 'jobs/' . $id . '/retry', 'POST', 'jobRetry' ),
			array( 'jobs/' . $id . '/rollback', 'POST', 'jobRollback' ),
			array( 'jobs/' . $id . '/advance', 'POST', 'jobAdvance' ),
			array( 'jobs/' . $id . '/retry-images', 'POST', 'jobRetryImages' ),
			array( 'jobs/' . $id . '/resync', 'POST', 'jobResync' ),
		);
		foreach ( $routes as $r ) {
			register_rest_route(
				self::NS,
				'/' . $r[0],
				array(
					'methods'             => $r[1],
					'callback'            => array( self::class, $r[2] ),
					'permission_callback' => array( self::class, 'permission' ),
				)
			);
			if ( 'GET' !== $r[1] ) {
				EntryPointRegistry::add(
					array(
						'type'                => 'rest',
						'name'                => $r[1] . ' /' . self::NS . '/' . $r[0],
						'capability'          => 'manage_woocommerce',
						'permission_callback' => array( self::class, 'permission' ),
						'callback'            => array( self::class, $r[2] ),
					)
				);
			}
		}
	}

	/**
	 * Error response.
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 * @return \WP_Error
	 */
	private static function error( string $code, string $message, int $status = 400 ): \WP_Error {
		return new \WP_Error(
			'catalogrelay_' . $code,
			$message,
			array(
				'status' => $status,
				'code'   => $code,
			)
		);
	}

	/**
	 * Refused upload.
	 *
	 * @param UploadException $e Exception.
	 * @return \WP_Error
	 */
	private static function uploadError( UploadException $e ): \WP_Error {
		$status = 'not_found' === $e->errorCode ? 404 : ( 'not_writable' === $e->errorCode ? 500 : 400 );
		return self::error( $e->errorCode, $e->getMessage(), $status );
	}

	// ---------------------------------------------------------------- uploads.

	/**
	 * POST uploads (multipart: file, encoding, delimiter).
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function upload( \WP_REST_Request $r ) {
		$files = $r->get_file_params();
		$file  = isset( $files['file'] ) && is_array( $files['file'] ) ? $files['file'] : null;
		$err   = $file ? ( isset( $file['error'] ) ? (int) $file['error'] : UPLOAD_ERR_NO_FILE ) : UPLOAD_ERR_NO_FILE;
		$sent  = isset( $_SERVER['CONTENT_LENGTH'] ) ? absint( wp_unslash( $_SERVER['CONTENT_LENGTH'] ) ) : 0; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- absint().
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'post_max_size' ) );
		// PHP drops the whole body (so no file arrives) when the request is larger than post_max_size.
		if ( UPLOAD_ERR_INI_SIZE === $err || UPLOAD_ERR_FORM_SIZE === $err || ( ! $file && $limit > 0 && $sent > $limit ) ) {
			$hint = null !== IncomingDir::dir() ? __( 'The file is larger than the upload limit. Put it in the server incoming directory and choose it there.', 'catalogrelay' ) : __( 'The file is larger than the upload limit of this server. Ask your host to raise upload_max_filesize, or have an administrator configure the server incoming directory (CATALOGRELAY_INCOMING_DIR).', 'catalogrelay' );
			return self::error( 'too_large', $hint, 413 );
		}
		if ( ! $file ) {
			return self::error( 'no_file', __( 'No file was sent.', 'catalogrelay' ) );
		}
		if ( in_array( $err, array( UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE, UPLOAD_ERR_EXTENSION ), true ) ) {
			return self::error( 'upload_failed', __( 'The server could not store the uploaded file: its temporary directory is missing or not writable, or a PHP extension stopped the upload. Ask your host to check the PHP upload settings.', 'catalogrelay' ), 500 );
		}
		if ( UPLOAD_ERR_OK !== $err ) {
			return self::error( 'upload_failed', __( 'The upload failed. Try again.', 'catalogrelay' ) );
		}
		try {
			$info = UploadService::create(
				(string) $file['tmp_name'],
				(string) ( $file['name'] ?? 'import.csv' ),
				array(
					'encoding'  => $r->get_param( 'encoding' ),
					'delimiter' => $r->get_param( 'delimiter' ),
				)
			);
		} catch ( UploadException $e ) {
			return self::uploadError( $e );
		}
		return new \WP_REST_Response( $info, 201 );
	}

	/**
	 * GET uploads/incoming.
	 *
	 * @return \WP_REST_Response
	 */
	public static function incomingList(): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'enabled' => null !== IncomingDir::dir(),
				'files'   => IncomingDir::files(),
			)
		);
	}

	/**
	 * POST uploads/incoming {name}.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function incomingTake( \WP_REST_Request $r ) {
		$path = IncomingDir::resolve( (string) $r->get_param( 'name' ) );
		if ( null === $path ) {
			return self::error( 'not_found', __( 'That file is not in the incoming directory.', 'catalogrelay' ), 404 );
		}
		try {
			$info = UploadService::create( $path, basename( $path ), array(), 'incoming' );
		} catch ( UploadException $e ) {
			return self::uploadError( $e );
		}
		return new \WP_REST_Response( $info, 201 );
	}

	/**
	 * GET uploads/<ref>.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function uploadInfo( \WP_REST_Request $r ) {
		$info = UploadService::info( (string) $r['ref'] );
		return $info ? new \WP_REST_Response( $info ) : self::error( 'not_found', __( 'The uploaded file no longer exists.', 'catalogrelay' ), 404 );
	}

	/**
	 * POST uploads/<ref>/reinterpret {encoding, delimiter}.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function uploadReinterpret( \WP_REST_Request $r ) {
		try {
			return new \WP_REST_Response(
				UploadService::reinterpret(
					(string) $r['ref'],
					array(
						'encoding'  => $r->get_param( 'encoding' ),
						'delimiter' => $r->get_param( 'delimiter' ),
					)
				)
			);
		} catch ( UploadException $e ) {
			return self::uploadError( $e );
		}
	}

	/**
	 * GET uploads/<ref>/mapping?template=1.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function mapping( \WP_REST_Request $r ) {
		$meta = FileStore::meta( (string) $r['ref'] );
		if ( ! $meta ) {
			return self::error( 'not_found', __( 'The uploaded file no longer exists.', 'catalogrelay' ), 404 );
		}
		$header   = array_map( 'strval', (array) $meta['header'] );
		$auto     = AutoMapper::map( $header );
		$out      = array(
			'map'      => $auto['map'],
			'columns'  => $auto['columns'],
			'unmapped' => $auto['unmapped'],
			'ignored'  => $auto['ignored'],
			'key_ok'   => $auto['key_ok'],
			'missing'  => array(),
			'template' => null,
		);
		$template = TemplateStore::get();
		if ( $r->get_param( 'template' ) && $template ) {
			$applied         = AutoMapper::applyTemplate( $header, $template );
			$out['map']      = $applied['map'];
			$out['missing']  = $applied['missing'];
			$out['key_ok']   = $applied['key_ok'];
			$out['template'] = $template['name'];
			$mapped          = array_flip( $applied['map'] );
			foreach ( $out['columns'] as $i => $col ) {
				$field                         = $mapped[ $col['index'] ] ?? null;
				$out['columns'][ $i ]['field'] = $field;
				$out['columns'][ $i ]['state'] = null !== $field ? 'mapped' : ( 'ignored' === $col['state'] ? 'ignored' : 'unmapped' );
			}
			$out['unmapped'] = array_values(
				array_map(
					static function ( $c ) {
						return $c['index'];
					},
					array_filter(
						$out['columns'],
						static function ( $c ) {
							return 'unmapped' === $c['state'];
						}
					)
				)
			);
		}
		return new \WP_REST_Response( $out );
	}

	/**
	 * GET fields.
	 *
	 * @return \WP_REST_Response
	 */
	public static function fields(): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'fields'   => FieldRegistry::catalog(),
				'decimal'  => wc_get_price_decimal_separator(),
				'thousand' => wc_get_price_thousand_separator(),
				'sample'   => array(
					'header' => SampleCsv::header(),
					'rows'   => SampleCsv::rows( wc_get_price_decimal_separator() ),
				),
			)
		);
	}

	// ---------------------------------------------------------------- templates.

	/**
	 * GET templates.
	 *
	 * @return \WP_REST_Response
	 */
	public static function templateGet(): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'template' => TemplateStore::get(),
				'limit'    => TemplateStore::LIMIT,
			)
		);
	}

	/**
	 * PUT templates {name, upload_ref, mapping, options}.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function templateSave( \WP_REST_Request $r ) {
		$meta = FileStore::meta( (string) $r->get_param( 'upload_ref' ) );
		if ( ! $meta ) {
			return self::error( 'not_found', __( 'The uploaded file no longer exists.', 'catalogrelay' ), 404 );
		}
		$map = array();
		foreach ( (array) $r->get_param( 'mapping' ) as $field => $index ) {
			// Columns of this file only (as JobFactory::base()): the template keeps only the fields it finds in the header.
			if ( FieldRegistry::isField( (string) $field ) && is_numeric( $index ) && (int) $index >= 0 && (int) $index < count( (array) $meta['header'] ) ) {
				$map[ (string) $field ] = (int) $index;
			}
		}
		if ( ! AutoMapper::keyOk( $map ) ) {
			return self::error( 'no_match_key', __( 'Map at least one matching column: ID or SKU.', 'catalogrelay' ) );
		}
		return new \WP_REST_Response( array( 'template' => TemplateStore::save( (string) $r->get_param( 'name' ), (array) $meta['header'], $map, (array) $r->get_param( 'options' ) ) ) );
	}

	/**
	 * DELETE templates.
	 *
	 * @return \WP_REST_Response
	 */
	public static function templateDelete(): \WP_REST_Response {
		TemplateStore::delete();
		return new \WP_REST_Response( array( 'deleted' => true ) );
	}

	// ---------------------------------------------------------------- jobs.

	/**
	 * Job refused as an error.
	 *
	 * @param JobRefused $e Exception.
	 * @return \WP_Error
	 */
	private static function refused( JobRefused $e ): \WP_Error {
		$status = in_array( $e->errorCode, array( 'not_found', 'upload_missing' ), true ) ? 404 : 409;
		if ( in_array( $e->errorCode, array( 'no_match_key', 'preview_required', 'preview_mismatch' ), true ) ) {
			$status = 400;
		}
		return self::error( $e->errorCode, $e->getMessage(), $status );
	}

	/**
	 * GET jobs: history, newest first (keyset by id).
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return \WP_REST_Response
	 */
	public static function jobs( \WP_REST_Request $r ): \WP_REST_Response {
		global $wpdb;
		$limit = max( 1, min( 50, (int) $r->get_param( 'per_page' ) > 0 ? (int) $r->get_param( 'per_page' ) : 20 ) );
		$after = (int) $r->get_param( 'after_id' );
		$types = array( ImportJobType::TYPE, 'catalogrelay.retry' );
		if ( filter_var( $r->get_param( 'include_dryrun' ), FILTER_VALIDATE_BOOLEAN ) ) {
			$types[] = DryRunJobType::TYPE;
		}
		$in    = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		$args  = array_merge( array( $wpdb->prefix . 'catalogrelay_jobs' ), $types );
		$where = "job_type IN ($in)";
		if ( $after > 0 ) {
			$where .= ' AND id < %d';
			$args[] = $after;
		}
		$args[] = $limit + 1;
		$ids    = (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE {$where} ORDER BY id DESC LIMIT %d", $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders generated from a list.
		$more   = count( $ids ) > $limit;
		$items  = array();
		foreach ( array_slice( $ids, 0, $limit ) as $job_id ) {
			$row = StatusPresenter::present( (int) $job_id );
			if ( $row ) {
				$items[] = $row;
			}
		}
		return new \WP_REST_Response(
			array(
				'jobs'       => $items,
				'next_after' => $more && $items ? $items[ count( $items ) - 1 ]['id'] : null,
			)
		);
	}

	/**
	 * POST jobs {type: import|dryrun, upload_ref, mapping, options, mode, plan_id, plan_hash, no_rollback_point}.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function jobCreate( \WP_REST_Request $r ) {
		$in = array(
			'upload_ref'        => (string) $r->get_param( 'upload_ref' ),
			'mapping'           => (array) $r->get_param( 'mapping' ),
			'options'           => (array) $r->get_param( 'options' ),
			'mode'              => (string) $r->get_param( 'mode' ),
			'plan_id'           => (int) $r->get_param( 'plan_id' ),
			'plan_hash'         => (string) $r->get_param( 'plan_hash' ),
			'no_rollback_point' => filter_var( $r->get_param( 'no_rollback_point' ), FILTER_VALIDATE_BOOLEAN ), // A form's "false" is false.
		);
		try {
			if ( 'import' === $r->get_param( 'type' ) ) {
				$res = JobFactory::createImport( $in );
				return new \WP_REST_Response(
					array(
						'job_id'   => $res['job_id'],
						'existing' => $res['existing'],
					),
					$res['existing'] ? 200 : 201
				);
			}
			return new \WP_REST_Response( array( 'job_id' => JobFactory::createDryRun( $in ) ), 201 );
		} catch ( JobRefused $e ) {
			return self::refused( $e );
		} catch ( JobsUnavailable $e ) {
			return self::error( 'jobs_unavailable', __( 'Action Scheduler is not available, so the job cannot run in the background.', 'catalogrelay' ), 503 );
		} catch ( \RuntimeException $e ) {
			// The library's exception (e.g. the job or the ledger batch could not be stored): an error, not a fatal "critical error".
			Logger::log(
				Logger::ERROR,
				'job.start_failed',
				array(
					'context' => array(
						'type'    => sanitize_key( (string) $r->get_param( 'type' ) ),
						'error'   => get_class( $e ),
						'message' => $e->getMessage(),
					),
				)
			);
			return self::error( 'start_failed', __( 'The job could not be started. Details are in the log.', 'catalogrelay' ), 500 );
		}
	}

	/**
	 * GET jobs/<id> (the progress poll).
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function jobGet( \WP_REST_Request $r ) {
		$row = StatusPresenter::present( (int) $r['id'] );
		return $row ? new \WP_REST_Response( $row ) : self::error( 'not_found', __( 'The job does not exist.', 'catalogrelay' ), 404 );
	}

	/**
	 * GET jobs/<id>/summary.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function jobSummary( \WP_REST_Request $r ) {
		$d   = Container::requireCurrent();
		$job = JobStore::find( $d, (int) $r['id'] );
		if ( ! $job || 0 !== strpos( $job->type, 'catalogrelay.' ) ) {
			return self::error( 'not_found', __( 'The job does not exist.', 'catalogrelay' ), 404 );
		}
		$totals = JobRowsRepo::getSentinel( $job->id, 'totals' );
		if ( ! $totals ) {
			$totals = 'rollback_preview' === JobParams::of( $job )->mode() ? array() : ImportJobType::totals(
				$job->id,
				array(
					'total'   => $job->total,
					'skipped' => $job->skipped,
					'failed'  => $job->failed,
				)
			);
		}
		$by_status = array();
		$texts     = array();
		foreach ( array( 'failed', 'warning', 'skipped', 'conflict' ) as $status ) {
			$by_status[ $status ] = JobRowsRepo::codeCounts( $job->id, $status );
			foreach ( array_keys( $by_status[ $status ] ) as $code ) {
				$texts[ $code ] = Messages::text( (string) $code );
			}
		}
		return new \WP_REST_Response(
			array(
				'totals'   => $totals,
				'failed'   => $by_status['failed'],
				'warning'  => $by_status['warning'],
				'skipped'  => $by_status['skipped'],
				'conflict' => $by_status['conflict'],
				'counts'   => JobRowsRepo::counts( $job->id ),
				'texts'    => $texts,
			)
		);
	}

	/**
	 * GET jobs/<id>/rows?status=&code=&field=&after_row=&after_id=&per_page=.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function jobRows( \WP_REST_Request $r ) {
		$d   = Container::requireCurrent();
		$job = JobStore::find( $d, (int) $r['id'] );
		if ( ! $job || 0 !== strpos( $job->type, 'catalogrelay.' ) ) {
			return self::error( 'not_found', __( 'The job does not exist.', 'catalogrelay' ), 404 );
		}
		$status = $r->get_param( 'status' );
		$page   = JobRowsRepo::page(
			$job->id,
			array(
				'status'    => $status ? array_map( 'sanitize_key', (array) explode( ',', (string) $status ) ) : array(),
				'code'      => sanitize_key( (string) $r->get_param( 'code' ) ),
				'field'     => sanitize_key( (string) $r->get_param( 'field' ) ),
				'after_row' => (int) $r->get_param( 'after_row' ),
				'after_id'  => (int) $r->get_param( 'after_id' ),
				'limit'     => (int) $r->get_param( 'per_page' ) > 0 ? (int) $r->get_param( 'per_page' ) : 50,
			)
		);
		$rows   = array();
		foreach ( $page['rows'] as $row ) {
			$diff   = '' === (string) $row['diff'] ? null : json_decode( (string) $row['diff'], true );
			$rows[] = array(
				'id'          => (int) $row['id'],
				'row'         => (int) $row['row_no'],
				'status'      => (string) $row['status'],
				'code'        => (string) $row['code'],
				'message'     => Messages::text( (string) $row['code'], (string) $row['message'] ),
				'product_id'  => (int) $row['product_id'],
				'fields'      => '' === (string) $row['fields'] ? array() : explode( ',', (string) $row['fields'] ),
				'diff'        => $diff,
				'resolved_by' => (int) $row['resolved_by'],
			);
		}
		return new \WP_REST_Response(
			array(
				'rows' => $rows,
				'next' => $page['next'],
			)
		);
	}

	/**
	 * POST jobs/<id>/(pause|resume|cancel|recover), also for the rollback jobs of imports (not pause).
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function jobControl( \WP_REST_Request $r ) {
		$d   = Container::requireCurrent();
		$job = JobStore::find( $d, (int) $r['id'] );
		if ( ! $job || ( 0 !== strpos( $job->type, 'catalogrelay.' ) && RollbackJob::TYPE !== $job->type ) ) {
			return self::error( 'not_found', __( 'The job does not exist.', 'catalogrelay' ), 404 );
		}
		// A paused rollback keeps its batch "rolling back" and the import page offers no way to resume it: never paused.
		$ok = ( RollbackJob::TYPE !== $job->type || 'pause' !== (string) $r['action'] ) && JobControl::handle( $d, $job->id, (string) $r['action'] );
		if ( ! $ok ) {
			return self::error( 'not_allowed', __( 'The job is not in a state that allows this action.', 'catalogrelay' ), 409 );
		}
		return new \WP_REST_Response( StatusPresenter::present( $job->id ) );
	}

	/**
	 * POST jobs/<id>/retry {include_codes, no_rollback_point}.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function jobRetry( \WP_REST_Request $r ) {
		try {
			$res = JobFactory::createRetry(
				(int) $r['id'],
				array(
					'include_codes'     => (array) $r->get_param( 'include_codes' ),
					'no_rollback_point' => filter_var( $r->get_param( 'no_rollback_point' ), FILTER_VALIDATE_BOOLEAN ),
				)
			);
		} catch ( JobRefused $e ) {
			return self::refused( $e );
		} catch ( JobsUnavailable $e ) {
			return self::error( 'jobs_unavailable', __( 'Action Scheduler is not available, so the job cannot run in the background.', 'catalogrelay' ), 503 );
		} catch ( \RuntimeException $e ) {
			// The library's exception (e.g. the ledger batch could not be stored): an error, not a fatal "critical error".
			Logger::log(
				Logger::ERROR,
				'retry.start_failed',
				array(
					'object_type' => 'job',
					'object_id'   => (string) (int) $r['id'],
					'context'     => array(
						'error'   => get_class( $e ),
						'message' => $e->getMessage(),
					),
				)
			);
			return self::error( 'retry_failed', __( 'The retry could not be started. Details are in the log.', 'catalogrelay' ), 500 );
		}
		return new \WP_REST_Response(
			array(
				'job_id'   => $res['job_id'],
				'existing' => $res['existing'],
			),
			$res['existing'] ? 200 : 201
		);
	}

	/**
	 * POST jobs/<id>/rollback {step: preview|confirm, preview_id, plan_hash, force_rows}.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function jobRollback( \WP_REST_Request $r ) {
		$id = (int) $r['id'];
		try {
			if ( 'confirm' === $r->get_param( 'step' ) ) {
				$jobs = RollbackService::confirm( $id, (int) $r->get_param( 'preview_id' ), (string) $r->get_param( 'plan_hash' ), array_map( 'intval', (array) $r->get_param( 'force_rows' ) ) );
				return new \WP_REST_Response( array( 'rollback_jobs' => $jobs ), 202 );
			}
			return new \WP_REST_Response( array( 'preview_id' => RollbackService::preview( $id ) ), 201 );
		} catch ( \RuntimeException $e ) {
			return self::rollbackError( $e );
		}
	}

	/**
	 * A rollback step that was refused or could not be started, as an error. When newer batches of the chain are
	 * already rolling back, the error says so and lists their jobs (`rollback_jobs`).
	 *
	 * @param \RuntimeException $e Exception (a reason code as message, or the library's exception).
	 * @return \WP_Error
	 */
	private static function rollbackError( \RuntimeException $e ): \WP_Error {
		$queued = array();
		if ( $e instanceof RollbackInterrupted && $e->getPrevious() instanceof \RuntimeException ) {
			$queued = $e->queued;
			$e      = $e->getPrevious();
		}
		if ( $e instanceof JobsUnavailable ) {
			$code = 'jobs_unavailable';
		} elseif ( $e instanceof BatchBusy ) {
			$code = 'rolling_back';
		} elseif ( $e instanceof BatchNotRollbackable ) {
			$code = 'no_rollback_point';
		} else {
			$code = $e->getMessage();
		}
		$map = array(
			'not_found'           => array( 404, __( 'The job does not exist.', 'catalogrelay' ) ),
			'not_import'          => array( 400, __( 'Only imports can be rolled back.', 'catalogrelay' ) ),
			'not_finished'        => array( 409, __( 'Wait until the import has finished.', 'catalogrelay' ) ),
			'retry_running'       => array( 409, __( 'Wait until the retry of this import has finished.', 'catalogrelay' ) ),
			'no_rollback_point'   => array( 409, __( 'This import has no rollback point.', 'catalogrelay' ) ),
			'expired'             => array( 409, __( 'The snapshots of this import have been deleted after their retention period.', 'catalogrelay' ) ),
			'already_rolled_back' => array( 409, __( 'This import has already been rolled back.', 'catalogrelay' ) ),
			'rolling_back'        => array( 409, __( 'A rollback is already running.', 'catalogrelay' ) ),
			'preview_expired'     => array( 409, __( 'The rollback preview is out of date. Run it again.', 'catalogrelay' ) ),
			'preview_mismatch'    => array( 400, __( 'The preview belongs to a different import.', 'catalogrelay' ) ),
			'jobs_unavailable'    => array( 503, __( 'Action Scheduler is not available, so the job cannot run in the background.', 'catalogrelay' ) ),
			'rollback_failed'     => array( 500, __( 'The rollback could not be started. Details are in the log.', 'catalogrelay' ) ),
		);
		if ( ! isset( $map[ $code ] ) ) {
			Logger::log(
				Logger::ERROR,
				'rollback.start_failed',
				array(
					'context' => array(
						'error'   => get_class( $e ),
						'message' => $e->getMessage(),
					),
				)
			);
			$code = 'rollback_failed';
		}
		$message = $map[ $code ][1];
		if ( $queued ) {
			$message .= ' ' . sprintf(
				/* translators: %d: number of import parts */
				_n( 'The rollback of %d newer part of the import was started. Run the rollback again when it has finished.', 'The rollback of %d newer parts of the import was started. Run the rollback again when they have finished.', count( $queued ), 'catalogrelay' ),
				count( $queued )
			);
		}
		return new \WP_Error(
			'catalogrelay_' . $code,
			$message,
			array(
				'status'        => $map[ $code ][0],
				'code'          => $code,
				'rollback_jobs' => $queued,
			)
		);
	}

	/**
	 * GET download-nonce: a fresh nonce for the CSV download links (the page's one expires while the page stays open, and
	 * a new login invalidates it at once).
	 *
	 * @return \WP_REST_Response
	 */
	public static function downloadNonce() {
		return new \WP_REST_Response( array( 'nonce' => wp_create_nonce( Page::DOWNLOAD ) ) );
	}

	/**
	 * POST jobs/<id>/advance: run one chunk inside this request when Action Scheduler is stalled (also a rollback job).
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function jobAdvance( \WP_REST_Request $r ) {
		$d   = Container::requireCurrent();
		$job = JobStore::find( $d, (int) $r['id'] );
		if ( ! $job || ( 0 !== strpos( $job->type, 'catalogrelay.' ) && RollbackJob::TYPE !== $job->type ) ) {
			return self::error( 'not_found', __( 'The job does not exist.', 'catalogrelay' ), 404 );
		}
		if ( ! in_array( $job->status, array( Job::QUEUED, Job::RUNNING ), true ) ) {
			return self::error( 'not_allowed', __( 'The job is not waiting.', 'catalogrelay' ), 409 );
		}
		if ( ! AsHealth::stalled() ) {
			return self::error( 'queue_running', __( 'The background queue is running; no need to advance the job here.', 'catalogrelay' ), 409 );
		}
		$res = InlineDriver::advance( $job->id, 8, 1 );
		return new \WP_REST_Response(
			array(
				'chunks' => $res->chunks,
				'state'  => $res->state,
				'job'    => StatusPresenter::present( $job->id ),
			)
		);
	}

	/**
	 * POST jobs/<id>/retry-images: queue the failed downloads again; nothing else is written.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function jobRetryImages( \WP_REST_Request $r ) {
		$d   = Container::requireCurrent();
		$job = JobStore::find( $d, (int) $r['id'] );
		if ( ! $job || ImportJobType::TYPE !== $job->type ) {
			return self::error( 'not_found', __( 'The import job does not exist.', 'catalogrelay' ), 404 );
		}
		$p = JobParams::of( $job );
		if ( ! FileStore::hasSource( $p->ref() ) ) {
			return self::error( 'source_expired', __( 'The import file has been deleted, so the image URLs are no longer available.', 'catalogrelay' ), 409 );
		}
		$rolled = StatusPresenter::rollbackState( $job );
		if ( '' !== $rolled ) {
			// The images would be set again on the products the rollback restored.
			if ( 'rolling_back' === $rolled ) {
				return self::error( 'rolling_back', __( 'This import is being rolled back, so its images are not downloaded again.', 'catalogrelay' ), 409 );
			}
			return self::error( 'rolled_back', __( 'This import has been rolled back, so its images are not downloaded again.', 'catalogrelay' ), 409 );
		}
		$queued = self::requeueImages( $job, $p );
		return new \WP_REST_Response( array( 'queued' => $queued ) );
	}

	/**
	 * Queue the images of every row that has an image warning. The queued count is added per page, so a request that dies
	 * midway still counts the downloads it queued.
	 *
	 * @param Job       $job Job.
	 * @param JobParams $p   Params.
	 * @return int
	 */
	public static function requeueImages( Job $job, JobParams $p ): int {
		$reader = new \Rotosix\CatalogRelay\Files\CsvReader( $p->path(), $p->delimiter() );
		$queued = 0;
		foreach ( array( 'image_failed', 'image_blocked' ) as $code ) {
			$after = 0;
			$id    = 0;
			do {
				$page  = JobRowsRepo::page(
					$job->id,
					array(
						'status'    => array( 'warning' ),
						'code'      => $code,
						'after_row' => $after,
						'after_id'  => $id,
						'limit'     => 200,
					)
				);
				$added = 0;
				foreach ( $page['rows'] as $row ) {
					if ( 1 !== preg_match( '/^images:(\d+)$/', (string) $row['fields'], $m ) ) {
						continue;
					}
					$cells = $reader->at( (int) $row['byte_offset'] );
					$idx   = $p->mapping()['images'] ?? null;
					if ( null === $cells || null === $idx || ! isset( $cells[ $idx ] ) ) {
						continue;
					}
					$urls = RowParser::splitList( (string) $cells[ $idx ] );
					$slot = (int) $m[1];
					if ( ! isset( $urls[ $slot ] ) ) {
						continue;
					}
					$args = array( $job->id, (int) $row['row_no'], (int) $row['byte_offset'], (int) $row['product_id'], $slot, $urls[ $slot ], 1 );
					if ( ! self::slotQueued( $args ) && ImageQueue::add( $args ) ) {
						++$added;
					}
				}
				if ( $added > 0 ) {
					JobRowsRepo::bump( $job->id, 'images_queued', $added );
					$queued += $added;
				}
				$after = $page['next'] ? $page['next']['row'] : 0;
				$id    = $page['next'] ? $page['next']['id'] : 0;
			} while ( $page['next'] );
		}
		return $queued;
	}

	/**
	 * Whether a download of this image slot waits or runs, whatever its attempt (a failed attempt schedules the next one,
	 * ImageAction / ImageQueue::retryLater()).
	 *
	 * @param array $args Action args of attempt 1.
	 * @return bool
	 */
	private static function slotQueued( array $args ): bool {
		for ( $attempt = 1; $attempt <= 3; $attempt++ ) {
			$args[6] = $attempt;
			if ( ImageQueue::queued( $args ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * POST jobs/<id>/resync: recompute the price range of the variable products the import or retry touched (a retry has
	 * its own items and ledger batch) and the counts of their terms.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function jobResync( \WP_REST_Request $r ) {
		$d   = Container::requireCurrent();
		$job = JobStore::find( $d, (int) $r['id'] );
		if ( ! $job || ! in_array( $job->type, array( ImportJobType::TYPE, RetryJobType::TYPE ), true ) ) {
			return self::error( 'not_found', __( 'The import job does not exist.', 'catalogrelay' ), 404 );
		}
		return new \WP_REST_Response( array( 'parents' => Finalizer::run( $job->id ) ) );
	}
}
