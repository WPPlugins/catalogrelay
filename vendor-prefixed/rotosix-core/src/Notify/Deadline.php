<?php
/**
 * Cooperative time limit for Site Health checks.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Notify;

/**
 * Handed to a check callback so long running checks can poll expired() and return early.
 */
final class Deadline {

	/**
	 * Absolute end time (microtime).
	 *
	 * @var float
	 */
	private $end;

	/**
	 * Constructor.
	 *
	 * @param float $seconds Allowed seconds from now.
	 */
	public function __construct( float $seconds ) {
		$this->end = microtime( true ) + $seconds;
	}

	/**
	 * Whether the time is up.
	 *
	 * @return bool
	 */
	public function expired(): bool {
		return microtime( true ) >= $this->end;
	}

	/**
	 * Seconds left (0 when expired).
	 *
	 * @return float
	 */
	public function remaining(): float {
		return max( 0.0, $this->end - microtime( true ) );
	}
}
