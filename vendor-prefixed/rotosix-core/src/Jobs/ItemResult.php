<?php
/**
 * Item outcome.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Jobs;

/**
 * Result of JobTypeInterface::processItem().
 */
final class ItemResult {

	const DONE    = 'done';
	const SKIPPED = 'skipped';
	const RETRY   = 'retry';
	const FAILED  = 'failed';

	/**
	 * One of the constants.
	 *
	 * @var string
	 */
	public $status;

	/**
	 * Product receipt (for example the id of a created object), at most 128 characters.
	 *
	 * @var string|null
	 */
	public $resultRef;

	/**
	 * Error code (40 characters).
	 *
	 * @var string|null
	 */
	public $errorCode;

	/**
	 * Error message (500 characters).
	 *
	 * @var string|null
	 */
	public $errorMsg;

	/**
	 * Constructor.
	 *
	 * @param string      $status    Status constant.
	 * @param string|null $resultRef Receipt.
	 * @param string|null $errorCode Error code.
	 * @param string|null $errorMsg  Error message.
	 */
	public function __construct( string $status, ?string $resultRef = null, ?string $errorCode = null, ?string $errorMsg = null ) {
		$this->status    = $status;
		$this->resultRef = null === $resultRef ? null : mb_substr( $resultRef, 0, 128, 'UTF-8' );
		$this->errorCode = null === $errorCode ? null : mb_substr( $errorCode, 0, 40, 'UTF-8' );
		$this->errorMsg  = null === $errorMsg ? null : mb_substr( $errorMsg, 0, 500, 'UTF-8' ); // Characters: a byte cut could split one, and wpdb refuses a query with invalid UTF-8.
	}

	/**
	 * Done.
	 *
	 * @param string|null $ref Receipt.
	 * @return self
	 */
	public static function done( ?string $ref = null ): self {
		return new self( self::DONE, $ref );
	}

	/**
	 * Skipped.
	 *
	 * @param string|null $code Reason code.
	 * @param string|null $msg  Message.
	 * @return self
	 */
	public static function skipped( ?string $code = null, ?string $msg = null ): self {
		return new self( self::SKIPPED, null, $code, $msg );
	}

	/**
	 * Retry later.
	 *
	 * @param string|null $code Error code.
	 * @param string|null $msg  Message.
	 * @return self
	 */
	public static function retry( ?string $code = null, ?string $msg = null ): self {
		return new self( self::RETRY, null, $code, $msg );
	}

	/**
	 * Failed for good.
	 *
	 * @param string|null $code Error code.
	 * @param string|null $msg  Message.
	 * @return self
	 */
	public static function failed( ?string $code = null, ?string $msg = null ): self {
		return new self( self::FAILED, null, $code, $msg );
	}
}
