<?php
/**
 * Admin entry points of the job engine.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Jobs;

use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;

/**
 * admin-ajax {prefix}job_progress (polled every 5 s by UIs) and admin-post {prefix}job_control. Capability and nonce are enforced
 * by EntryPointRegistry before these callbacks run.
 */
final class JobControl {

	/**
	 * Run a control action.
	 *
	 * @param ProductDescriptor $d      Product.
	 * @param int               $jobId  Job.
	 * @param string            $action pause|resume|cancel|recover.
	 * @return bool
	 */
	public static function handle( ProductDescriptor $d, int $jobId, string $action ): bool {
		$engine = new Engine( $d );
		switch ( $action ) {
			case 'pause':
				return $engine->pause( $jobId );
			case 'resume':
				return $engine->resume( $jobId );
			case 'cancel':
				return $engine->cancel( $jobId );
			case 'recover':
				return $engine->recover( $jobId );
		}
		return false;
	}

	/**
	 * admin-ajax progress handler.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 */
	public static function ajaxProgress( ProductDescriptor $d ): void {
		$id = isset( $_REQUEST['job_id'] ) ? absint( wp_unslash( $_REQUEST['job_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified by EntryPointRegistry.
		$p  = $id > 0 ? JobProgressService::get( $d, $id ) : null;
		if ( null === $p ) {
			wp_send_json_error( array( 'code' => 'job_not_found' ), 404 );
		}
		wp_send_json_success( $p );
	}

	/**
	 * admin-post control handler.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 */
	public static function adminPost( ProductDescriptor $d ): void {
		$id     = isset( $_REQUEST['job_id'] ) ? absint( wp_unslash( $_REQUEST['job_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified by EntryPointRegistry.
		$action = isset( $_REQUEST['control'] ) ? sanitize_key( wp_unslash( $_REQUEST['control'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$ok     = self::handle( $d, $id, $action );
		$back   = wp_get_referer();
		wp_safe_redirect( add_query_arg( 'rotosix_job_' . ( $ok ? 'ok' : 'failed' ), $id, $back ? $back : admin_url() ) );
		exit;
	}
}
