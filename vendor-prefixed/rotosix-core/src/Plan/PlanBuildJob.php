<?php
/**
 * Built-in job type core.plan.build.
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
 * Builds a plan in chunks: each chunk asks the source for up to OPS_PER_CHUNK operations (read-only, under the dry-run guard),
 * extends the hash chain (kept in the cursor) and hands the batch to processItem(), which stores it with one multi-row INSERT.
 * The plan is sealed in finish().
 */
final class PlanBuildJob implements JobTypeInterface {

	const TYPE          = 'core.plan.build';
	const OPS_PER_CHUNK = 500;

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
	 * No older cursor formats exist.
	 *
	 * @param int   $fromVersion Version.
	 * @param array $data        Data.
	 * @return array|null
	 */
	public function migrateCursor( int $fromVersion, array $data ): ?array {
		return null;
	}

	/**
	 * Building does not need to be exclusive.
	 *
	 * @param array $params Params.
	 * @return string
	 */
	public function exclusiveGroup( array $params ): string {
		return '';
	}

	/**
	 * Options: one batch item per chunk.
	 *
	 * @return array
	 */
	public function options(): array {
		return array(
			'budget_s'  => 8,
			'max_chunk' => 1,
		);
	}

	/**
	 * Read the next batch of operations.
	 *
	 * @param Job   $job      Job.
	 * @param array $cursor   Cursor: src, seq, chain.
	 * @param int   $maxItems Unused (one batch item per chunk).
	 * @return Chunk
	 * @throws \RuntimeException When the plan is no longer building, has no source or an operation cannot be stored.
	 */
	public function nextChunk( Job $job, array $cursor, int $maxItems ): Chunk {
		$plan_id = (int) ( $job->params['plan_id'] ?? 0 );
		$plan    = PlanStore::find( $this->d, $plan_id );
		if ( ! $plan || PlanStore::BUILDING !== $plan['status'] ) {
			throw new \RuntimeException( 'The plan is not being built any more.' );
		}
		$source = PlanBuilder::source( $this->d, (string) $plan['plan_type'] );
		if ( ! $source ) {
			throw new \RuntimeException( 'No plan source is registered for ' . $plan['plan_type'] );
		}
		DryRunGuard::enter();
		try {
			$result = $source->nextOps( (array) ( $job->params['params'] ?? array() ), (array) ( $cursor['src'] ?? array() ), self::OPS_PER_CHUNK );
		} finally {
			DryRunGuard::leave();
		}
		$ops  = (array) ( $result[0] ?? array() );
		$next = $result[1] ?? null;
		$seq  = (int) ( $cursor['seq'] ?? 0 );
		$hash = (string) ( $cursor['chain'] ?? '' );
		$rows = array();
		foreach ( $ops as $op ) {
			if ( ! $op instanceof PlanOp ) {
				throw new \RuntimeException( 'Plan sources must return PlanOp objects.' );
			}
			++$seq;
			$op_hash = $op->opHash();
			if ( ! self::storable( $op, $op_hash ) ) {
				throw new \RuntimeException( sprintf( 'Plan operation %d cannot be stored unchanged: its values must be valid UTF-8 text, numbers, booleans, null, arrays or JSON-serializable objects.', $seq ) );
			}
			$hash   = Fingerprint::chain( $hash, $op_hash );
			$rows[] = array(
				'seq'  => $seq,
				'hash' => $op_hash,
				'op'   => $op->toArray(),
			);
		}
		$items = $rows ? array( new ItemRef( 'ops:' . $rows[0]['seq'], array( 'rows' => $rows ) ) ) : array();
		return new Chunk(
			$items,
			array(
				'src'   => null === $next ? array() : (array) $next,
				'seq'   => $seq,
				'chain' => $hash,
			),
			null === $next
		);
	}

	/**
	 * Whether the operation reads back from its stored columns with the same hash: the hash is taken over Canonical
	 * (strings that are not UTF-8 become null, objects their public properties), the columns hold the JSON text, so such a
	 * value could never be sealed (build_inconsistent) or would execute with a value nobody previewed.
	 *
	 * @param PlanOp $op   Operation.
	 * @param string $hash Its hash.
	 * @return bool
	 */
	private static function storable( PlanOp $op, string $hash ): bool {
		$json = wp_json_encode( array( $op->opType, $op->adapter, $op->objectRef, $op->changes, $op->preFp, $op->riskTagString(), $op->opKey ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$back = false === $json ? null : json_decode( $json, true );
		return is_array( $back ) && is_array( $back[3] ) && $back[6] === $op->opKey && Fingerprint::opHash( (string) $back[0], (string) $back[1], (string) $back[2], $back[3], (string) $back[4], (string) $back[5] ) === $hash;
	}

	/**
	 * Store one batch of operations (idempotent).
	 *
	 * @param Job     $job  Job.
	 * @param ItemRef $item Batch.
	 * @return ItemResult
	 */
	public function processItem( Job $job, ItemRef $item ): ItemResult {
		global $wpdb;
		$plan_id = (int) ( $job->params['plan_id'] ?? 0 );
		$rows    = (array) ( $item->payload['rows'] ?? array() );
		if ( null === $this->insertBatch( $plan_id, $rows ) ) {
			return ItemResult::retry( 'db_error', 'Could not store the operations: ' . $wpdb->last_error ); // Not a duplicate key: nothing was stored.
		}
		$missing = $this->missing( $plan_id, $rows );
		if ( $missing ) {
			$plan = PlanStore::find( $this->d, $plan_id );
			if ( ! $plan || PlanStore::BUILDING !== $plan['status'] ) {
				return ItemResult::failed( 'plan_sealed', 'Operations cannot be added after the plan is sealed.' );
			}
			return ItemResult::failed( 'duplicate_op_key', 'Operation keys must be unique within a plan (seq ' . $missing[0] . ').' );
		}
		return ItemResult::done();
	}

	/**
	 * Multi-row INSERT guarded by plans.status = building (AC-004-2: nothing can be appended after sealing).
	 *
	 * @param int   $planId Plan.
	 * @param array $rows   Rows {seq, hash, op}.
	 * @return int|null Rows inserted, null when the statement failed.
	 */
	private function insertBatch( int $planId, array $rows ): ?int {
		global $wpdb;
		if ( ! $rows ) {
			return 0;
		}
		$selects = array();
		$args    = array();
		foreach ( $rows as $i => $row ) {
			$op        = $row['op'];
			$selects[] = ( 0 === $i )
				? 'SELECT %d AS plan_id, %d AS seq, %s AS op_key, %s AS op_type, %s AS adapter, %s AS object_ref, %s AS changes_json, %d AS risk_level, %s AS risk_tags, %s AS pre_fp, %s AS op_hash'
				: 'SELECT %d, %d, %s, %s, %s, %s, %s, %d, %s, %s, %s';
			$tags      = PlanOp::fromArray( $op )->riskTagString(); // The value the op hash was taken over.
			array_push(
				$args,
				$planId,
				(int) $row['seq'],
				(string) $op['op_key'],
				(string) $op['op_type'],
				(string) $op['adapter'],
				(string) $op['object_ref'],
				(string) wp_json_encode( $op['changes'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
				(int) $op['risk_level'],
				$tags,
				(string) $op['pre_fp'],
				(string) $row['hash']
			);
		}
		$args = array_merge( array( Schema::table( $this->d, 'plan_ops' ) ), $args, array( Schema::table( $this->d, 'plans' ), $planId ) );
		$sql  = 'INSERT IGNORE INTO %i (plan_id, seq, op_key, op_type, adapter, object_ref, changes_json, risk_level, risk_tags, pre_fp, op_hash) SELECT * FROM (' . implode( ' UNION ALL ', $selects ) . " ) AS v WHERE EXISTS (SELECT 1 FROM %i WHERE id = %d AND status = 'building')";
		$n    = $wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- built from fixed fragments.
		return is_int( $n ) ? $n : null;
	}

	/**
	 * Sequence numbers of a batch that are not stored with the expected hash.
	 *
	 * @param int   $planId Plan.
	 * @param array $rows   Batch rows.
	 * @return int[]
	 */
	private function missing( int $planId, array $rows ): array {
		global $wpdb;
		if ( ! $rows ) {
			return array();
		}
		$first  = (int) $rows[0]['seq'];
		$last   = (int) $rows[ count( $rows ) - 1 ]['seq'];
		$stored = $wpdb->get_results( $wpdb->prepare( 'SELECT seq, op_hash FROM %i WHERE plan_id = %d AND seq BETWEEN %d AND %d', Schema::table( $this->d, 'plan_ops' ), $planId, $first, $last ), ARRAY_A );
		$stored = array_column( (array) $stored, 'op_hash', 'seq' );
		$out    = array();
		foreach ( $rows as $row ) {
			if ( ( $stored[ $row['seq'] ] ?? null ) !== $row['hash'] ) {
				$out[] = (int) $row['seq'];
			}
		}
		return $out;
	}

	/**
	 * A batch whose item row was left "started": it is applied when every operation is stored.
	 *
	 * @param Job     $job  Job.
	 * @param ItemRef $item Batch.
	 * @return int
	 */
	public function reconcile( Job $job, ItemRef $item ): int {
		$rows = (array) ( $item->payload['rows'] ?? array() );
		return $this->missing( (int) ( $job->params['plan_id'] ?? 0 ), $rows ) ? ReconcileResult::NOT_APPLIED : ReconcileResult::APPLIED;
	}

	/**
	 * Seal the plan (ready) or mark it failed.
	 *
	 * @param Job   $job     Job.
	 * @param array $summary Job summary.
	 * @return void
	 */
	public function finish( Job $job, array $summary ): void {
		global $wpdb;
		$plan_id = (int) ( $job->params['plan_id'] ?? 0 );
		$plan    = PlanStore::find( $this->d, $plan_id );
		if ( ! $plan || PlanStore::BUILDING !== $plan['status'] ) {
			return;
		}
		if ( Job::COMPLETED !== $summary['status'] ) {
			PlanStore::transition( $this->d, $plan_id, array( PlanStore::BUILDING ), PlanStore::FAILED, array( 'meta_json' => (string) wp_json_encode( array( 'reason' => 'build_' . $summary['status'] ) ) ) );
			return;
		}
		$ops      = Schema::table( $this->d, 'plan_ops' );
		$cursor   = json_decode( (string) $job->cursorJson, true );
		$expected = is_array( $cursor ) ? (string) ( $cursor['d']['chain'] ?? '' ) : '';
		$fold     = array(
			'chain'    => '',
			'last'     => 0,
			'count'    => 0,
			'tampered' => false,
		);
		$total    = 0;
		do {
			$fold   = PlanStore::foldChain( $this->d, $plan_id, $fold['last'], $fold['chain'], 2000 ) + array( 'tampered' => false );
			$total += $fold['count'];
			if ( $fold['tampered'] ) {
				break;
			}
		} while ( $fold['count'] >= 2000 );
		$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE plan_id = %d', $ops, $plan_id ) );
		if ( $fold['tampered'] || $count !== $total || $fold['chain'] !== $expected ) {
			PlanStore::transition( $this->d, $plan_id, array( PlanStore::BUILDING ), PlanStore::FAILED, array( 'meta_json' => (string) wp_json_encode( array( 'reason' => 'build_inconsistent' ) ) ) );
			return;
		}
		$by_type = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT op_type, COUNT(*) AS n, SUM(risk_level > 0) AS risky FROM %i WHERE plan_id = %d GROUP BY op_type', $ops, $plan_id ), ARRAY_A ) as $row ) {
			$by_type[ $row['op_type'] ] = array(
				'count' => (int) $row['n'],
				'risky' => (int) $row['risky'],
			);
		}
		$risky = array_sum( array_column( $by_type, 'risky' ) );
		$tags  = array();
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT risk_tags FROM %i WHERE plan_id = %d AND risk_tags <> ''", $ops, $plan_id ) ) as $joined ) {
			foreach ( explode( ',', (string) $joined ) as $tag ) {
				$tags[ $tag ] = true;
			}
		}
		$sum_json = (string) wp_json_encode(
			array(
				'total'     => $count,
				'by_type'   => $by_type,
				'risky'     => (int) $risky,
				'risk_tags' => array_keys( $tags ),
			)
		);
		$bytes    = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(LENGTH(changes_json) + LENGTH(object_ref) + LENGTH(op_key) + LENGTH(risk_tags) + LENGTH(adapter) + LENGTH(op_type) + 200), 0) FROM %i WHERE plan_id = %d', $ops, $plan_id ) );
		PlanStore::transition(
			$this->d,
			$plan_id,
			array( PlanStore::BUILDING ),
			PlanStore::READY,
			array(
				'content_hash' => $fold['chain'],
				'chain_state'  => $fold['chain'],
				'op_count'     => $count,
				'size_bytes'   => $bytes + strlen( $sum_json ),
				'summary_json' => $sum_json,
				'expires_at'   => gmdate( 'Y-m-d H:i:s', time() + PlanBuilder::TTL ),
			)
		);
	}
}
