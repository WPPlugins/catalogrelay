<?php
/**
 * Control flow of a halted CLI command in tests.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Api;

/**
 * Thrown by non-process CliIo implementations from halt() so command code stops where the real process would.
 */
final class CliExit extends \RuntimeException {

	/**
	 * Exit code.
	 *
	 * @var int
	 */
	public $exitCode;

	/**
	 * Constructor.
	 *
	 * @param int $code Exit code.
	 */
	public function __construct( int $code ) {
		$this->exitCode = $code;
		parent::__construct( 'exit ' . $code );
	}
}
