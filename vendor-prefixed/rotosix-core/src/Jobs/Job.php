<?php
/**
 * Job value object.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Jobs;

/**
 * A snapshot of a jobs row.
 */
final class Job {

	const QUEUED                 = 'queued';
	const RUNNING                = 'running';
	const PAUSED                 = 'paused';
	const CANCELLED              = 'cancelled';
	const COMPLETED              = 'completed';
	const COMPLETED_WITH_FAILURE = 'completed_with_failures';
	const FAILED                 = 'failed';
	const NEEDS_MANUAL           = 'needs_manual';

	/**
	 * Terminal states (finish() is called for each).
	 */
	const TERMINAL = array( self::CANCELLED, self::COMPLETED, self::COMPLETED_WITH_FAILURE, self::FAILED );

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
	 * Status.
	 *
	 * @var string
	 */
	public $status = self::QUEUED;

	/**
	 * Pending control: '', pause or cancel.
	 *
	 * @var string
	 */
	public $control = '';

	/**
	 * Exclusive group.
	 *
	 * @var string
	 */
	public $group = '';

	/**
	 * Decoded params.
	 *
	 * @var array
	 */
	public $params = array();

	/**
	 * Raw stored cursor JSON.
	 *
	 * @var string|null
	 */
	public $cursorJson = null;

	/**
	 * Total when known.
	 *
	 * @var int|null
	 */
	public $total = null;

	/**
	 * Counters.
	 *
	 * @var int
	 */
	public $processed = 0;

	/**
	 * Failed items.
	 *
	 * @var int
	 */
	public $failed = 0;

	/**
	 * Skipped items.
	 *
	 * @var int
	 */
	public $skipped = 0;

	/**
	 * Creator.
	 *
	 * @var int
	 */
	public $createdBy = 0;

	/**
	 * Raw row.
	 *
	 * @var array
	 */
	public $row = array();

	/**
	 * Build from a database row.
	 *
	 * @param array $row Row.
	 * @return self
	 */
	public static function fromRow( array $row ): self {
		$job             = new self();
		$job->row        = $row;
		$job->id         = (int) $row['id'];
		$job->type       = (string) $row['job_type'];
		$job->status     = (string) $row['status'];
		$job->control    = (string) $row['control'];
		$job->group      = (string) $row['exclusive_group'];
		$params          = isset( $row['params_json'] ) ? json_decode( (string) $row['params_json'], true ) : array();
		$job->params     = is_array( $params ) ? $params : array();
		$job->cursorJson = isset( $row['cursor_json'] ) ? (string) $row['cursor_json'] : null;
		$job->total      = isset( $row['total'] ) ? (int) $row['total'] : null;
		$job->processed  = (int) $row['processed'];
		$job->failed     = (int) $row['failed'];
		$job->skipped    = (int) $row['skipped'];
		$job->createdBy  = (int) $row['created_by'];
		return $job;
	}

	/**
	 * Whether the status is terminal.
	 *
	 * @return bool
	 */
	public function isTerminal(): bool {
		return in_array( $this->status, self::TERMINAL, true );
	}
}
