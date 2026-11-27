<?php
/**
 * Execution context handed to appliers.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Plan;

use Rotosix\CatalogRelay\Vendor\Core\Jobs\Job;
use Rotosix\CatalogRelay\Vendor\Core\Ledger\Batch;
use Rotosix\CatalogRelay\Vendor\Core\Ledger\Ledger;
use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;
use Rotosix\CatalogRelay\Vendor\Core\Loader\Schema;

/**
 * Plan id, execution job and a lazily opened ledger batch tied to the plan.
 */
final class ExecContext {

	/**
	 * Product.
	 *
	 * @var ProductDescriptor
	 */
	public $product;

	/**
	 * Plan id.
	 *
	 * @var int
	 */
	public $planId;

	/**
	 * Execution job.
	 *
	 * @var Job
	 */
	public $job;

	/**
	 * Constructor.
	 *
	 * @param ProductDescriptor $d      Product.
	 * @param int               $planId Plan id.
	 * @param Job               $job    Execution job.
	 */
	public function __construct( ProductDescriptor $d, int $planId, Job $job ) {
		$this->product = $d;
		$this->planId  = $planId;
		$this->job     = $job;
	}

	/**
	 * The ledger batch of this plan's execution (created on first use, found again after a restart).
	 * Needs the "ledger" module.
	 *
	 * @param array $opts Ledger::beginBatch() options for the first call (batch_type defaults to the plan type).
	 * @return Batch
	 */
	public function batch( array $opts = array() ): Batch {
		global $wpdb;
		$d  = $this->product;
		$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE plan_id = %d ORDER BY id LIMIT 1', Schema::table( $d, 'ledger_batches' ), $this->planId ) );
		if ( $id > 0 ) {
			$batch = Ledger::batchFor( $d, $id );
			if ( $batch ) {
				return $batch;
			}
		}
		$plan = PlanStore::find( $d, $this->planId );
		return Ledger::beginBatchFor(
			$d,
			(string) ( $opts['batch_type'] ?? ( $plan ? $plan['plan_type'] : 'plan' ) ),
			array_merge(
				array(
					'plan_id' => $this->planId,
					'job_id'  => $this->job->id,
				),
				$opts
			)
		);
	}
}
