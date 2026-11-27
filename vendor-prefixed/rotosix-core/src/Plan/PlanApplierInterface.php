<?php
/**
 * Plan applier contract.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Plan;

use Rotosix\CatalogRelay\Vendor\Core\Jobs\ItemResult;
use Rotosix\CatalogRelay\Vendor\Core\Ledger\SnapshotAdapterInterface;

/**
 * Optional: preview-only plans do not need one. Implementations may also provide
 * reconcile( PlanOp $op, ExecContext $ctx ): int (ReconcileResult::*) to settle an operation whose process died mid-way;
 * without it such an operation is failed with "needs_review".
 */
interface PlanApplierInterface {

	/**
	 * Apply one operation.
	 *
	 * @param PlanOp      $op  Operation.
	 * @param ExecContext $ctx Context.
	 * @return ItemResult
	 */
	public function apply( PlanOp $op, ExecContext $ctx ): ItemResult;

	/**
	 * Adapter used to fingerprint the operation's object just before it is applied.
	 *
	 * @param PlanOp $op Operation.
	 * @return SnapshotAdapterInterface
	 */
	public function adapterFor( PlanOp $op ): SnapshotAdapterInterface;
}
