<?php
/**
 * Output sink of the CLI commands.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Api;

/**
 * Keeps the command logic independent of the WP_CLI class (testable without it). stdout carries data only; every
 * hint or message for people goes to stderr (AC-007-3).
 */
interface CliIo {

	/**
	 * Write one line to stdout.
	 *
	 * @param string $line Text.
	 * @return void
	 */
	public function out( string $line ): void;

	/**
	 * Write one line to stderr.
	 *
	 * @param string $line Text.
	 * @return void
	 */
	public function err( string $line ): void;

	/**
	 * Print one record as a key/value table on stdout.
	 *
	 * @param array $row Record (scalar values).
	 * @return void
	 */
	public function table( array $row ): void;

	/**
	 * End the process with an exit code; must not return.
	 *
	 * @param int $code Exit code.
	 * @return void
	 */
	public function halt( int $code ): void;
}
