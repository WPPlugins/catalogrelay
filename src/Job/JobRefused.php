<?php
/**
 * A job request was refused.
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Job;

/**
 * Carries the machine readable reason.
 */
final class JobRefused extends \RuntimeException {

	/**
	 * Reason code.
	 *
	 * @var string
	 */
	public $errorCode;

	/**
	 * Constructor.
	 *
	 * @param string $errorCode Code.
	 * @param string $message   Message.
	 */
	public function __construct( string $errorCode, string $message ) {
		parent::__construct( $message );
		$this->errorCode = $errorCode;
	}
}
