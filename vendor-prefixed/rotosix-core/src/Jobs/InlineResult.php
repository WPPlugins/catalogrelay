<?php
/**
 * Result of an inline advance.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Jobs;

/**
 * Value object returned by InlineDriver::advance().
 */
final class InlineResult {

	/**
	 * Job status after advancing.
	 *
	 * @var string
	 */
	public $status;

	/**
	 * Chunks executed.
	 *
	 * @var int
	 */
	public $chunks;

	/**
	 * Seconds spent.
	 *
	 * @var float
	 */
	public $elapsed_s; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase

	/**
	 * Whether the remainder was handed to Action Scheduler.
	 *
	 * @var bool
	 */
	public $handed_to_as; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase

	/**
	 * State of the last engine run (Engine::run(): ran, waiting, denied, busy, memory, ...; '' when none ran).
	 *
	 * @var string
	 */
	public $state;

	/**
	 * Constructor.
	 *
	 * @param string $status  Status.
	 * @param int    $chunks  Chunks.
	 * @param float  $elapsed Seconds.
	 * @param bool   $handed  Handed to Action Scheduler.
	 * @param string $state   Last engine state.
	 */
	public function __construct( string $status, int $chunks, float $elapsed, bool $handed, string $state = '' ) {
		$this->status       = $status;
		$this->chunks       = $chunks;
		$this->elapsed_s    = $elapsed;
		$this->handed_to_as = $handed;
		$this->state        = $state;
	}
}
