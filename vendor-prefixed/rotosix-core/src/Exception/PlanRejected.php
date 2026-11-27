<?php
/**
 * A plan operation was refused (not_found, plan_not_executable, not_ready, expired, hash_mismatch).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Exception;

/**
 * A plan operation was refused (not_found, plan_not_executable, not_ready, expired, hash_mismatch).
 */
class PlanRejected extends \RuntimeException {

	/**
	 * Machine readable reason.
	 *
	 * @var string
	 */
	private $reason;

	/**
	 * Constructor.
	 *
	 * @param string $reason  Reason code.
	 * @param string $message Developer message.
	 */
	public function __construct( string $reason, string $message = '' ) {
		$this->reason = $reason;
		parent::__construct( '' !== $message ? $message : $reason );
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
