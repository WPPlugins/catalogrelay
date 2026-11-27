<?php
/**
 * Error with a machine code and an HTTP-like status, shared by REST and CLI.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Exception;

/**
 * A request could not be served (not found, conflict, bad argument...). Rendered by Api\ErrorFactory.
 */
class ApiError extends \RuntimeException {

	/**
	 * Machine readable code.
	 *
	 * @var string
	 */
	private $errorCode;

	/**
	 * HTTP-like status.
	 *
	 * @var int
	 */
	private $status;

	/**
	 * Extra error data for the caller (e.g. the job id a --wait gave up on).
	 *
	 * @var array
	 */
	private $data;

	/**
	 * Constructor.
	 *
	 * @param string $errorCode Code.
	 * @param string $message   Message for the caller.
	 * @param int    $status    Status (400, 404, 409...).
	 * @param array  $data      Extra error data (next to `status`).
	 */
	public function __construct( string $errorCode, string $message, int $status = 400, array $data = array() ) {
		$this->errorCode = $errorCode;
		$this->status    = $status;
		$this->data      = $data;
		parent::__construct( $message );
	}

	/**
	 * Machine readable code.
	 *
	 * @return string
	 */
	public function errorCode(): string {
		return $this->errorCode;
	}

	/**
	 * Status.
	 *
	 * @return int
	 */
	public function status(): int {
		return $this->status;
	}

	/**
	 * Extra error data.
	 *
	 * @return array
	 */
	public function data(): array {
		return $this->data;
	}
}
