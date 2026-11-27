<?php
/**
 * WP-CLI backed output.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Api;

/**
 * Real output: data through WP_CLI::line (plain, never coloured), messages on stderr, halt via WP_CLI::halt.
 */
final class WpCliIo implements CliIo {

	/**
	 * Stdout line.
	 *
	 * @param string $line Text.
	 * @return void
	 */
	public function out( string $line ): void {
		\WP_CLI::line( $line );
	}

	/**
	 * Stderr line.
	 *
	 * @param string $line Text.
	 * @return void
	 */
	public function err( string $line ): void {
		fwrite( STDERR, $line . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- stderr of a CLI process.
	}

	/**
	 * Table output.
	 *
	 * @param array $row Record.
	 * @return void
	 */
	public function table( array $row ): void {
		\WP_CLI\Utils\format_items( 'table', array( $row ), array_keys( $row ) );
	}

	/**
	 * Exit.
	 *
	 * @param int $code Code.
	 * @return void
	 */
	public function halt( int $code ): void {
		\WP_CLI::halt( $code );
	}
}
