<?php
/**
 * Upload refused.
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Files;

/**
 * Carries a machine readable code (empty_file, header_only, unclosed_quote, unsupported_format, ...).
 */
final class UploadException extends \RuntimeException {

	/**
	 * Error code.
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
