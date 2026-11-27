<?php
/**
 * A rollback confirmation stopped after it had queued part of the chain.
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Job;

/**
 * Carries the rollback jobs already queued (newer batches) and, as the previous exception, why the next one failed.
 */
final class RollbackInterrupted extends \RuntimeException {

	/**
	 * Rollback job ids queued before the failure.
	 *
	 * @var int[]
	 */
	public $queued;

	/**
	 * Constructor.
	 *
	 * @param int[]             $queued Rollback job ids.
	 * @param \RuntimeException $cause  Why the next batch could not be rolled back.
	 */
	public function __construct( array $queued, \RuntimeException $cause ) {
		parent::__construct( $cause->getMessage(), 0, $cause ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the message is returned as JSON or escaped on render, never echoed raw.
		$this->queued = $queued;
	}
}
