<?php
/**
 * Built-in job type core.plan.execute.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Plan;

use Rotosix\CatalogRelay\Vendor\Core\Jobs\Chunk;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\ItemRef;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\ItemResult;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\Job;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\JobTypeInterface;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\ReconcileResult;
use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;
use Rotosix\CatalogRelay\Vendor\Core\Loader\Schema;

/**
 * Executes a confirmed plan: first a verify phase that re-derives the hash chain from the stored operations and compares
 * it with the sealed content hash (AC-004-2), then one item per operation: the object fingerprint must still equal the
 * plan's pre-state fingerprint, otherwise the operation is skipped as "state changed" (AC-004-3).
 */
final class PlanExecuteJob implements JobTypeInterface {

	const TYPE         = 'core.plan.execute';
	const VERIFY_BATCH = 2000;

	/**
	 * Product.
	 *
	 * @var ProductDescriptor
	 */
	private $d;

	/**
	 * Constructor.
	 *
	 * @param ProductDescriptor $d Product.
	 */
	public function __construct( ProductDescriptor $d ) {
		$this->d = $d;
	}

	/**
	 * Type id.
	 *
	 * @return string
	 */
	public function type(): string {
		return self::TYPE;
	}

	/**
	 * Cursor version.
	 *
	 * @return int
	 */
	public function cursorVersion(): int {
		return 1;
	}

	/**
	 * No older formats.
	 *
	 * @param int   $fromVersion Version.
	 * @param array $data        Data.
	 * @return array|null
	 */
	public function migrateCursor( int $fromVersion, array $data ): ?array {
		return null;
	}

	/**
	 * Plan executions can share an exclusive group with the product's own jobs through the plan meta.
	 *
	 * @param array $params Params (exclusive_group optional).
	 * @return string
	 */
	public function exclusiveGroup( array $params ): string {
		return isset( $params['exclusive_group'] ) ? substr( (string) $params['exclusive_group'], 0, 64 ) : '';
	}

	/**
	 * Options.
	 *
	 * @return array
	 */
	public function options(): array {
		return array(
			'budget_s'  => 8,
			'max_chunk' => 100,
		);
	}

	/**
	 * Verify phase, then apply phase.
	 *
	 * @param Job   $job      Job.
	 * @param array $cursor   Cursor: phase, after, chain.
	 * @param int   $maxItems Items per chunk in the apply phase.
	 * @return Chunk
	 * @throws \RuntimeException When the plan is not executing for this job or the stored operations no longer match the
	 *                           sealed hash.
	 */
	public function nextChunk( Job $job, array $cursor, int $maxItems ): Chunk {
		global $wpdb;
		$plan_id = (int) ( $job->params['plan_id'] ?? 0 );
		$phase   = (string) ( $cursor['phase'] ?? 'verify' );
		$after   = (int) ( $cursor['after'] ?? 0 );
		$plan    = PlanStore::find( $this->d, $plan_id );
		if ( ! $plan ) {
			throw new \RuntimeException( 'plan_not_found' );
		}
		if ( ! $this->executingFor( $plan, $job ) ) {
			throw new \RuntimeException( 'plan_not_executing: the plan is not being executed by this job' );
		}
		if ( 'verify' === $phase ) {
			$fold = PlanStore::foldChain( $this->d, $plan_id, $after, (string) ( $cursor['chain'] ?? '' ), self::VERIFY_BATCH );
			if ( $fold['tampered'] ) {
				throw new \RuntimeException( 'plan_hash_mismatch: an operation was modified after sealing' );
			}
			if ( $fold['count'] >= self::VERIFY_BATCH ) {
				return new Chunk(
					array(),
					array(
						'phase' => 'verify',
						'after' => $fold['last'],
						'chain' => $fold['chain'],
					),
					false,
					(int) $plan['op_count']
				); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
			}
			if ( ! hash_equals( (string) $plan['content_hash'], $fold['chain'] ) ) {
				throw new \RuntimeException( 'plan_hash_mismatch: the operations differ from the previewed plan' );
			}
			return new Chunk(
				array(),
				array(
					'phase' => 'apply',
					'after' => 0,
				),
				false,
				(int) $plan['op_count']
			); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
		}
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT seq, op_key FROM %i WHERE plan_id = %d AND seq > %d AND exec_status = 'pending' ORDER BY seq LIMIT %d", Schema::table( $this->d, 'plan_ops' ), $plan_id, $after, $maxItems ), ARRAY_A );
		$items = array();
		$last  = $after;
		foreach ( (array) $rows as $row ) {
			$items[] = new ItemRef( (string) $row['op_key'], array( 'seq' => (int) $row['seq'] ) );
			$last    = (int) $row['seq'];
		}
		return new Chunk(
			$items,
			array(
				'phase' => 'apply',
				'after' => $last,
			),
			count( $items ) < $maxItems
		); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
	}

	/**
	 * Execute one operation.
	 *
	 * @param Job     $job  Job.
	 * @param ItemRef $item Item.
	 * @return ItemResult
	 */
	public function processItem( Job $job, ItemRef $item ): ItemResult {
		global $wpdb;
		$plan_id = (int) ( $job->params['plan_id'] ?? 0 );
		$plan    = PlanStore::find( $this->d, $plan_id );
		$row     = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE plan_id = %d AND op_key = %s', Schema::table( $this->d, 'plan_ops' ), $plan_id, $item->key ), ARRAY_A );
		if ( ! $plan || ! $row ) {
			return ItemResult::failed( 'op_missing', 'The operation no longer exists.' );
		}
		if ( 'pending' !== $row['exec_status'] ) {
			return self::recorded( $row ); // Executed before an interruption: report that outcome, never apply again.
		}
		if ( ! $this->executingFor( $plan, $job ) ) {
			return ItemResult::failed( 'plan_not_executing', 'The plan is not being executed by this job.' );
		}
		$applier = PlanExecutor::applier( $this->d, (string) $plan['plan_type'] );
		if ( ! $applier ) {
			return ItemResult::failed( 'no_applier', 'No applier is registered for this plan type.' );
		}
		$op = PlanOp::fromRow( $row );
		if ( '' !== $op->preFp ) {
			$current = $applier->adapterFor( $op )->fingerprint( $op->objectRef );
			if ( ( null === $current ? Fingerprint::ABSENT : $current ) !== $op->preFp ) {
				$this->setStatus( $plan_id, (string) $row['op_key'], 'skipped_changed', 'State changed since the preview.' );
				return ItemResult::skipped( 'state_changed', 'State changed since the preview.' );
			}
		}
		$result = $applier->apply( $op, new ExecContext( $this->d, $plan_id, $job ) );
		switch ( $result->status ) {
			case ItemResult::DONE:
				$this->setStatus( $plan_id, (string) $row['op_key'], 'done', (string) $result->resultRef );
				break;
			case ItemResult::SKIPPED:
				$this->setStatus( $plan_id, (string) $row['op_key'], 'skipped_changed', (string) ( $result->errorMsg ?? $result->errorCode ) );
				break;
			case ItemResult::FAILED:
				$this->setStatus( $plan_id, (string) $row['op_key'], 'failed', (string) ( $result->errorMsg ?? $result->errorCode ) );
				break;
		}
		return $result;
	}

	/**
	 * Whether the plan is executing for this job: a job queued by a confirmation that was then reverted (a listener threw)
	 * must not apply anything, nor run next to the job of a later confirmation. exec_job_id is stored after enqueue(), so
	 * it is still empty while a job runs inline.
	 *
	 * @param array $plan Plan row.
	 * @param Job   $job  Job.
	 * @return bool
	 */
	private function executingFor( array $plan, Job $job ): bool {
		return PlanStore::EXECUTING === $plan['status'] && ( empty( $plan['exec_job_id'] ) || (int) $plan['exec_job_id'] === $job->id );
	}

	/**
	 * The outcome recorded for an operation that is no longer pending.
	 *
	 * @param array $row plan_ops row.
	 * @return ItemResult
	 */
	private static function recorded( array $row ): ItemResult {
		$msg = (string) $row['exec_msg'];
		switch ( $row['exec_status'] ) {
			case 'done':
				return ItemResult::done( '' === $msg ? null : $msg ); // exec_msg holds the receipt of a done operation.
			case 'skipped_changed':
				return ItemResult::skipped( 'state_changed', $msg );
		}
		return ItemResult::failed( 'op_failed', $msg );
	}

	/**
	 * Record the execution status of an operation.
	 *
	 * @param int    $planId Plan.
	 * @param string $opKey  Operation key.
	 * @param string $status Status.
	 * @param string $msg    Message.
	 * @return void
	 */
	private function setStatus( int $planId, string $opKey, string $status, string $msg ): void {
		global $wpdb;
		$wpdb->update(
			Schema::table( $this->d, 'plan_ops' ),
			array(
				'exec_status' => $status,
				'exec_msg'    => mb_substr( $msg, 0, 255, 'UTF-8' ), // Characters: wpdb refuses a statement with a split one.
			),
			array(
				'plan_id' => $planId,
				'op_key'  => $opKey,
			)
		);
	}

	/**
	 * Settle an operation left "started": already recorded, or ask the applier's optional reconcile().
	 *
	 * @param Job     $job  Job.
	 * @param ItemRef $item Item.
	 * @return int
	 */
	public function reconcile( Job $job, ItemRef $item ): int {
		global $wpdb;
		$plan_id = (int) ( $job->params['plan_id'] ?? 0 );
		$row     = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE plan_id = %d AND op_key = %s', Schema::table( $this->d, 'plan_ops' ), $plan_id, $item->key ), ARRAY_A );
		if ( ! $row ) {
			return ReconcileResult::INDETERMINATE;
		}
		if ( 'pending' !== $row['exec_status'] ) {
			// Recorded before the interruption: only a done operation was applied; for a failed or skipped one processItem()
			// reports the recorded outcome (without applying anything).
			return 'done' === $row['exec_status'] ? ReconcileResult::APPLIED : ReconcileResult::NOT_APPLIED;
		}
		$plan    = PlanStore::find( $this->d, $plan_id );
		$applier = $plan ? PlanExecutor::applier( $this->d, (string) $plan['plan_type'] ) : null;
		if ( $applier && method_exists( $applier, 'reconcile' ) ) {
			return (int) $applier->reconcile( PlanOp::fromRow( $row ), new ExecContext( $this->d, $plan_id, $job ) );
		}
		return ReconcileResult::INDETERMINATE;
	}

	/**
	 * Record the outcome on the plan.
	 *
	 * @param Job   $job     Job.
	 * @param array $summary Job summary.
	 * @return void
	 */
	public function finish( Job $job, array $summary ): void {
		global $wpdb;
		$plan_id = (int) ( $job->params['plan_id'] ?? 0 );
		$plan    = PlanStore::find( $this->d, $plan_id );
		if ( ! $plan || ! $this->executingFor( $plan, $job ) ) {
			return; // Settled already, or the plan is executing for another job.
		}
		$ops    = Schema::table( $this->d, 'plan_ops' );
		$ok_job = in_array( $summary['status'], array( Job::COMPLETED, Job::COMPLETED_WITH_FAILURE ), true );
		// Operations the engine settled without processItem() recording them (undecidable or repeated interruptions, retries
		// used up, a status update that failed): their job item holds the outcome. Only the others were never run.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i o INNER JOIN %i i ON i.job_id = %d AND i.item_key = o.op_key SET o.exec_status = CASE i.status WHEN 'done' THEN 'done' WHEN 'skipped' THEN 'skipped_changed' ELSE 'failed' END, o.exec_msg = LEFT( CASE i.status WHEN 'done' THEN COALESCE( i.result_ref, '' ) ELSE COALESCE( NULLIF( i.error_msg, '' ), i.error_code, '' ) END, 255 ) WHERE o.plan_id = %d AND o.exec_status = 'pending' AND i.status IN ('done', 'skipped', 'failed')",
				$ops,
				Schema::table( $this->d, 'job_items' ),
				$job->id,
				$plan_id
			)
		);
		if ( $ok_job ) {
			$wpdb->query( $wpdb->prepare( "UPDATE %i SET exec_status = 'failed', exec_msg = %s WHERE plan_id = %d AND exec_status = 'pending'", $ops, 'Not executed.', $plan_id ) );
		}
		$counts = array(
			'done'            => 0,
			'skipped_changed' => 0,
			'failed'          => 0,
			'pending'         => 0,
		);
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT exec_status, COUNT(*) AS n FROM %i WHERE plan_id = %d GROUP BY exec_status', $ops, $plan_id ), ARRAY_A ) as $row ) {
			$counts[ $row['exec_status'] ] = (int) $row['n'];
		}
		$summary_json         = json_decode( (string) $plan['summary_json'], true );
		$summary_json         = is_array( $summary_json ) ? $summary_json : array();
		$summary_json['exec'] = $counts + array( 'job_status' => $summary['status'] );
		$values               = array(
			'summary_json' => (string) wp_json_encode( $summary_json ),
			'expires_at'   => gmdate( 'Y-m-d H:i:s', time() + 7 * DAY_IN_SECONDS ),
		);
		PlanStore::transition( $this->d, $plan_id, array( PlanStore::EXECUTING ), $ok_job ? PlanStore::EXECUTED : PlanStore::FAILED, $values );
	}
}
