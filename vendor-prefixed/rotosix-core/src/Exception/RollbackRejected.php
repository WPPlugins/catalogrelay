<?php
/**
 * A rollback request was refused (not_found, already_rolled_back, expired).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Exception;

/**
 * A rollback request was refused (not_found, already_rolled_back, expired).
 */
class RollbackRejected extends \RuntimeException {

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
