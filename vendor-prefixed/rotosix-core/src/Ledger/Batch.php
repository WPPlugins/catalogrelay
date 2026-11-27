<?php
/**
 * Ledger batch value object.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Ledger;

/**
 * A ledger_batches row.
 */
final class Batch {

	/**
	 * Id.
	 *
	 * @var int
	 */
	public $id = 0;

	/**
	 * Type.
	 *
	 * @var string
	 */
	public $type = '';

	/**
	 * Label.
	 *
	 * @var string
	 */
	public $label = '';

	/**
	 * Status.
	 *
	 * @var string
	 */
	public $status = 'open';

	/**
	 * Whether the batch appears in the generic rollback list and accepts rollbackBatch().
	 *
	 * @var bool
	 */
	public $rollbackable = true;

	/**
	 * Whether guardedWrite() stores snapshots.
	 *
	 * @var bool
	 */
	public $snapshots = true;

	/**
	 * UTC expiry or null for "never".
	 *
	 * @var string|null
	 */
	public $expires_at = null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase

	/**
	 * Plan id.
	 *
	 * @var int|null
	 */
	public $plan_id = null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase

	/**
	 * Job id.
	 *
	 * @var int|null
	 */
	public $job_id = null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase

	/**
	 * Rollback job id.
	 *
	 * @var int|null
	 */
	public $rollback_job_id = null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase

	/**
	 * Objects with a ledger row.
	 *
	 * @var int
	 */
	public $object_count = 0; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase

	/**
	 * Snapshot bytes.
	 *
	 * @var int
	 */
	public $snapshot_bytes = 0; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase

	/**
	 * Decoded summary.
	 *
	 * @var array
	 */
	public $summary = array();

	/**
	 * Creation time (UTC).
	 *
	 * @var string|null
	 */
	public $created_at = null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase

	/**
	 * Build from a row.
	 *
	 * @param array $row Row.
	 * @return self
	 */
	public static function fromRow( array $row ): self {
		$b                  = new self();
		$b->id              = (int) $row['id'];
		$b->type            = (string) $row['batch_type'];
		$b->label           = (string) $row['label'];
		$b->status          = (string) $row['status'];
		$b->rollbackable    = (bool) (int) $row['rollbackable'];
		$b->snapshots       = (bool) (int) $row['snapshots'];
		$b->expires_at      = isset( $row['expires_at'] ) ? (string) $row['expires_at'] : null;
		$b->plan_id         = isset( $row['plan_id'] ) ? (int) $row['plan_id'] : null;
		$b->job_id          = isset( $row['job_id'] ) ? (int) $row['job_id'] : null;
		$b->rollback_job_id = isset( $row['rollback_job_id'] ) ? (int) $row['rollback_job_id'] : null;
		$b->object_count    = (int) $row['object_count'];
		$b->snapshot_bytes  = (int) $row['snapshot_bytes'];
		$summary            = isset( $row['summary_json'] ) ? json_decode( (string) $row['summary_json'], true ) : array();
		$b->summary         = is_array( $summary ) ? $summary : array();
		$b->created_at      = isset( $row['created_at'] ) ? (string) $row['created_at'] : null;
		return $b;
	}

	/**
	 * Whether the batch is past its retention: expired by the cleanup, or past expires_at before the cleanup reached it.
	 *
	 * @return bool
	 */
	public function isExpired(): bool {
		return 'expired' === $this->status || ( null !== $this->expires_at && strtotime( $this->expires_at . ' UTC' ) <= time() );
	}
}
