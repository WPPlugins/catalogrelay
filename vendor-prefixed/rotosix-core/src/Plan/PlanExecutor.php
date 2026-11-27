<?php
/**
 * Plan confirmation and execution (CORE-FR-004).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Plan;

use Rotosix\CatalogRelay\Vendor\Core\Exception\InvalidArgument;
use Rotosix\CatalogRelay\Vendor\Core\Exception\PlanRejected;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\Engine;
use Rotosix\CatalogRelay\Vendor\Core\Loader\Container;
use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;
use Rotosix\CatalogRelay\Vendor\Core\Loader\Schema;

/**
 * confirm() is the only way a plan starts executing. The admin-post entry point has already checked capability and nonce.
 */
final class PlanExecutor {

	/**
	 * Registered appliers: product id => plan type => applier.
	 *
	 * @var array<string,array<string,PlanApplierInterface>>
	 */
	private static $appliers = array();

	/**
	 * Register the applier of a plan type.
	 *
	 * @param string               $planType Plan type.
	 * @param PlanApplierInterface $applier  Applier.
	 * @return void
	 */
	public static function registerApplier( string $planType, PlanApplierInterface $applier ): void {
		self::$appliers[ Container::requireCurrent()->id ][ $planType ] = $applier;
	}

	/**
	 * Look up an applier.
	 *
	 * @param ProductDescriptor $d    Product.
	 * @param string            $type Plan type.
	 * @return PlanApplierInterface|null
	 */
	public static function applier( ProductDescriptor $d, string $type ): ?PlanApplierInterface {
		return self::$appliers[ $d->id ][ $type ] ?? null;
	}

	/**
	 * Confirm a plan and start executing it.
	 *
	 * @param int    $planId   Plan.
	 * @param string $hashSeen Content hash the user saw in the preview.
	 * @param array  $opts     inline_s (int).
	 * @return int Execution job id.
	 * @throws PlanRejected With reason not_found, plan_not_executable, not_ready, expired or hash_mismatch, or the reason a
	 *                      product returned from `{p}core_plan_confirm_refusal`.
	 */
	public static function confirm( int $planId, string $hashSeen, array $opts = array() ): int {
		return self::confirmFor( Container::requireCurrent(), $planId, $hashSeen, $opts );
	}

	/**
	 * confirm() for an explicit product.
	 *
	 * @param ProductDescriptor $d        Product.
	 * @param int               $planId   Plan.
	 * @param string            $hashSeen Hash seen.
	 * @param array             $opts     Options.
	 * @return int
	 * @throws PlanRejected On refusal.
	 */
	public static function confirmFor( ProductDescriptor $d, int $planId, string $hashSeen, array $opts = array() ): int {
		global $wpdb;
		$plan = PlanStore::find( $d, $planId );
		if ( ! $plan ) {
			throw new PlanRejected( 'not_found', 'The plan does not exist.' );
		}
		if ( 'preview' === $plan['mode'] ) {
			throw new PlanRejected( 'plan_not_executable', 'This plan cannot be executed.' );
		}
		if ( PlanStore::READY !== $plan['status'] ) { // Before the operation count: it is 0 until the plan is sealed.
			throw new PlanRejected( PlanStore::EXPIRED === $plan['status'] ? 'expired' : 'not_ready', 'The plan is not ready to be confirmed.' );
		}
		if ( (int) $plan['op_count'] < 1 || ! self::applier( $d, (string) $plan['plan_type'] ) ) {
			throw new PlanRejected( 'plan_not_executable', 'This plan cannot be executed.' );
		}
		if ( strtotime( (string) $plan['expires_at'] . ' UTC' ) <= time() ) {
			throw new PlanRejected( 'expired', 'The plan has expired: preview it again.' );
		}
		if ( '' === $hashSeen || ! hash_equals( (string) $plan['content_hash'], strtolower( $hashSeen ) ) ) {
			throw new PlanRejected( 'hash_mismatch', 'The plan changed since it was previewed.' );
		}
		// Product preconditions that hold for every entry point (its own routes, admin-post, the core REST/CLI commands).
		$refusal = apply_filters( $d->prefix . 'core_plan_confirm_refusal', '', $plan );
		if ( is_string( $refusal ) && '' !== $refusal ) {
			throw new PlanRejected( $refusal, 'The product refused to confirm the plan.' );
		}
		$n = $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'executing' WHERE id = %d AND status = 'ready' AND expires_at > UTC_TIMESTAMP()", Schema::table( $d, 'plans' ), $planId ) );
		if ( 1 !== $n ) {
			throw new PlanRejected( 'not_ready', 'The plan is no longer ready (it was confirmed, expired or discarded).' );
		}
		try {
			PlanStore::announce( $d, $planId, PlanStore::EXECUTING, (string) $plan['plan_type'], PlanStore::READY );
			$job = ( new Engine( $d ) )->enqueue(
				PlanExecuteJob::TYPE,
				array(
					'plan_id'         => $planId,
					'exclusive_group' => (string) ( $opts['exclusive_group'] ?? '' ),
				),
				array( 'inline_s' => (int) ( $opts['inline_s'] ?? 0 ) )
			);
		} catch ( \Throwable $e ) {
			// A job that was queued anyway (a listener threw afterwards) refuses to run: the plan is not executing for it.
			$wpdb->update(
				Schema::table( $d, 'plans' ),
				array( 'status' => PlanStore::READY ),
				array(
					'id'     => $planId,
					'status' => PlanStore::EXECUTING,
				)
			); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
			throw $e;
		}
		$wpdb->update( Schema::table( $d, 'plans' ), array( 'exec_job_id' => $job ), array( 'id' => $planId ), array( '%d' ), array( '%d' ) );
		return $job;
	}

	/**
	 * Forget appliers (tests).
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$appliers = array();
	}
}
