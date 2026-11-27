<?php
/**
 * A keyset page of batches.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Ledger;

/**
 * Result of Ledger::batches().
 */
final class BatchPage {

	/**
	 * Batches, newest first.
	 *
	 * @var Batch[]
	 */
	public $batches = array();

	/**
	 * Pass as after_id to get the next (older) page; null on the last page.
	 *
	 * @var int|null
	 */
	public $next_after_id = null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase
}
