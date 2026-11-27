<?php
/**
 * A keyset page of ledger rows.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Ledger;

/**
 * Result of Ledger::rows().
 */
final class RowPage {

	/**
	 * Rows.
	 *
	 * @var LedgerRow[]
	 */
	public $rows = array();

	/**
	 * Pass as after_id to get the next page; null on the last page.
	 *
	 * @var int|null
	 */
	public $next_after_id = null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase
}
