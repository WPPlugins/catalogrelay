<?php
/**
 * Ledger row value object.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Ledger;

/**
 * One object of a batch. subject_hash is never exposed.
 */
final class LedgerRow {

	/**
	 * Id.
	 *
	 * @var int
	 */
	public $id = 0;

	/**
	 * Adapter id.
	 *
	 * @var string
	 */
	public $adapter = '';

	/**
	 * Object reference.
	 *
	 * @var string
	 */
	public $object_ref = ''; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase

	/**
	 * State.
	 *
	 * @var string
	 */
	public $state = '';

	/**
	 * Fingerprint before the write ('' = the object did not exist).
	 *
	 * @var string
	 */
	public $snapshot_fp = ''; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase

	/**
	 * Fingerprint after the write.
	 *
	 * @var string|null
	 */
	public $post_fp = null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase

	/**
	 * Quarantine expiry.
	 *
	 * @var string|null
	 */
	public $quarantine_until = null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase

	/**
	 * Decoded snapshot, only when requested.
	 *
	 * @var array|null
	 */
	public $snapshot = null;
}
