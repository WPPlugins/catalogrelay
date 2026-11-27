<?php
/**
 * One error shape for REST and CLI (CORE-FR-007).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Api;

use Rotosix\CatalogRelay\Vendor\Core\Exception\ApiError;
use Rotosix\CatalogRelay\Vendor\Core\Exception\BatchBusy;
use Rotosix\CatalogRelay\Vendor\Core\Exception\BatchNotRollbackable;
use Rotosix\CatalogRelay\Vendor\Core\Exception\InvalidArgument;
use Rotosix\CatalogRelay\Vendor\Core\Exception\JobsUnavailable;
use Rotosix\CatalogRelay\Vendor\Core\Exception\PlanRejected;
use Rotosix\CatalogRelay\Vendor\Core\Exception\RollbackRejected;
use Rotosix\CatalogRelay\Vendor\Core\Log\Logger;

/**
 * Turns throwables into the unified error body {code, message, data:{status}} (AC-007-1, AC-007-4).
 * Unknown throwables never leak their message; they are logged as `api.internal_error` instead.
 */
final class ErrorFactory {

	/**
	 * Plan rejection reasons to status.
	 */
	const PLAN_STATUS = array(
		'not_found'           => 404,
		'plan_not_executable' => 409,
		'not_ready'           => 409,
		'expired'             => 410,
		'hash_mismatch'       => 409,
	);

	/**
	 * Rollback rejection reasons to status.
	 */
	const ROLLBACK_STATUS = array(
		'not_found'           => 404,
		'already_rolled_back' => 409,
		'expired'             => 410,
	);

	/**
	 * Body array of a throwable: {code, message, data:{status}}.
	 *
	 * @param \Throwable $e Throwable.
	 * @return array
	 */
	public static function body( \Throwable $e ): array {
		list( $code, $message, $status ) = self::classify( $e );
		return array(
			'code'    => $code,
			'message' => $message,
			'data'    => array( 'status' => $status ) + ( $e instanceof ApiError ? $e->data() : array() ),
		);
	}

	/**
	 * WP_Error of a throwable (WordPress renders it with the same body).
	 *
	 * @param \Throwable $e Throwable.
	 * @return \WP_Error
	 */
	public static function wpError( \Throwable $e ): \WP_Error {
		$b = self::body( $e );
		return new \WP_Error( $b['code'], $b['message'], $b['data'] );
	}

	/**
	 * Build a WP_Error directly.
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 * @param int    $status  Status.
	 * @return \WP_Error
	 */
	public static function error( string $code, string $message, int $status ): \WP_Error {
		return new \WP_Error( $code, $message, array( 'status' => $status ) );
	}

	/**
	 * Classify a throwable.
	 *
	 * @param \Throwable $e Throwable.
	 * @return array {code, message, status}
	 */
	private static function classify( \Throwable $e ): array {
		if ( $e instanceof ApiError ) {
			return array( $e->errorCode(), $e->getMessage(), $e->status() );
		}
		if ( $e instanceof PlanRejected ) {
			$r = $e->reason();
			return array( 0 === strpos( $r, 'plan_' ) ? $r : 'plan_' . $r, self::planMessage( $r ), self::PLAN_STATUS[ $r ] ?? 409 );
		}
		if ( $e instanceof RollbackRejected ) {
			$r = $e->reason();
			return array( 'rollback_' . $r, self::rollbackMessage( $r ), self::ROLLBACK_STATUS[ $r ] ?? 409 );
		}
		if ( $e instanceof BatchNotRollbackable ) {
			return array( 'batch_not_rollbackable', __( 'This batch has no rollback point.', 'catalogrelay' ), 409 );
		}
		if ( $e instanceof BatchBusy ) {
			return array( 'batch_busy', __( 'This batch is being rolled back right now.', 'catalogrelay' ), 409 );
		}
		if ( $e instanceof JobsUnavailable ) {
			return array( 'jobs_unavailable', __( 'The background queue is not available.', 'catalogrelay' ), 503 );
		}
		if ( $e instanceof InvalidArgument ) {
			return array( 'invalid_argument', $e->getMessage(), 400 );
		}
		Logger::log(
			Logger::ERROR,
			'api.internal_error',
			array(
				'context' => array(
					'error'   => get_class( $e ),
					'message' => $e->getMessage(),
					'at'      => basename( $e->getFile() ) . ':' . $e->getLine(),
				),
			)
		);
		return array( 'internal_error', __( 'The request could not be completed.', 'catalogrelay' ), 500 );
	}

	/**
	 * Message of a plan rejection.
	 *
	 * @param string $reason Reason.
	 * @return string
	 */
	private static function planMessage( string $reason ): string {
		switch ( $reason ) {
			case 'not_found':
				return __( 'Plan not found.', 'catalogrelay' );
			case 'expired':
				return __( 'The plan has expired. Please preview again.', 'catalogrelay' );
			case 'hash_mismatch':
				return __( 'The plan changed since it was previewed. Please preview again.', 'catalogrelay' );
			case 'plan_not_executable':
				return __( 'This plan cannot be executed: it is a preview, or it has nothing to apply.', 'catalogrelay' );
			case 'not_ready':
				return __( 'The plan is not ready to be confirmed.', 'catalogrelay' );
			default:
				return __( 'The plan can no longer be applied. Please preview again.', 'catalogrelay' );
		}
	}

	/**
	 * Message of a rollback rejection.
	 *
	 * @param string $reason Reason.
	 * @return string
	 */
	private static function rollbackMessage( string $reason ): string {
		switch ( $reason ) {
			case 'not_found':
				return __( 'Batch not found.', 'catalogrelay' );
			case 'expired':
				return __( 'The retention period has passed; rollback is no longer possible.', 'catalogrelay' );
			default:
				return __( 'This batch has already been rolled back.', 'catalogrelay' );
		}
	}
}
