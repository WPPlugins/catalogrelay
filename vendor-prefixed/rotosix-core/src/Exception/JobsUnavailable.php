<?php
/**
 * Batch processing is unavailable.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Exception;

/**
 * Thrown by JobEngine::enqueue() when Action Scheduler cannot be used. Reason: no_as, as_too_old, not_ready.
 */
class JobsUnavailable extends \RuntimeException {

	/**
	 * Machine readable reason.
	 *
	 * @var string
	 */
	private $reason;

	/**
	 * Constructor.
	 *
	 * @param string $reason no_as|as_too_old|not_ready.
	 */
	public function __construct( string $reason ) {
		$this->reason = $reason;
		parent::__construct( 'Batch processing is unavailable: it needs the Action Scheduler that ships with WooCommerce (' . $reason . ').' );
	}

	/**
	 * Reason code.
	 *
	 * @return string
	 */
	public function reason(): string {
		return $this->reason;
	}
}
