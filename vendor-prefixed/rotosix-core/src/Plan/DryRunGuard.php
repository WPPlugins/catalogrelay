<?php
/**
 * Dry-run guard (AC-004-1).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Plan;

use Rotosix\CatalogRelay\Vendor\Core\Exception\DryRunViolation;

/**
 * While a plan is being built every write path of the library (Ledger::guardedWrite, adapter restore) refuses to run.
 */
final class DryRunGuard {

	/**
	 * Nesting depth.
	 *
	 * @var int
	 */
	private static $depth = 0;

	/**
	 * Enter dry-run mode.
	 *
	 * @return void
	 */
	public static function enter(): void {
		++self::$depth;
	}

	/**
	 * Leave dry-run mode.
	 *
	 * @return void
	 */
	public static function leave(): void {
		self::$depth = max( 0, self::$depth - 1 );
	}

	/**
	 * Whether dry-run mode is active.
	 *
	 * @return bool
	 */
	public static function active(): bool {
		return self::$depth > 0;
	}

	/**
	 * Refuse to continue in dry-run mode.
	 *
	 * @param string $what Description of the attempted write.
	 * @return void
	 * @throws DryRunViolation When active.
	 */
	public static function assertWritable( string $what ): void {
		if ( self::$depth > 0 ) {
			throw new DryRunViolation( 'Write refused while building a plan: ' . $what );
		}
	}

	/**
	 * Reset (tests).
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$depth = 0;
	}
}
