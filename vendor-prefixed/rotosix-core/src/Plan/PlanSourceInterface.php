<?php
/**
 * Plan source contract.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Plan;

/**
 * Read-only producer of plan operations; runs inside the core.plan.build job under the dry-run guard.
 */
interface PlanSourceInterface {

	/**
	 * Plan type id.
	 *
	 * @return string
	 */
	public function planType(): string;

	/**
	 * Next operations after the cursor. Must not write anything and must be deterministic for the same cursor.
	 *
	 * @param array $params Params given to PlanBuilder::begin().
	 * @param array $cursor Source cursor (empty at the start).
	 * @param int   $maxOps Suggested maximum.
	 * @return array {PlanOp[], array|null}: the operations and the next cursor (null = no more).
	 */
	public function nextOps( array $params, array $cursor, int $maxOps ): array;
}
