<?php
/**
 * Delimiter detection (P09-FR-001).
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Files;

/**
 * Chooses among comma, semicolon, tab and pipe from the first records of a normalized (UTF-8) file.
 */
final class DelimiterSniffer {

	const CANDIDATES = array( ',', ';', "\t", '|' );

	/**
	 * Detect the delimiter.
	 *
	 * @param string $sample First bytes of the normalized file (at least a few records).
	 * @param int    $records Number of records to look at.
	 * @return string
	 */
	public static function detect( string $sample, int $records = 20 ): string {
		$best      = ',';
		$best_cols = 0;
		$best_ok   = -1;
		foreach ( self::CANDIDATES as $delimiter ) {
			$stream = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			fwrite( $stream, $sample ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			rewind( $stream );
			$counts = array();
			for ( $i = 0; $i < $records; $i++ ) {
				$row = fgetcsv( $stream, 0, $delimiter, '"', '' );
				if ( false === $row ) {
					break;
				}
				if ( array( null ) === $row ) {
					continue;
				}
				$counts[] = count( $row );
			}
			fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			if ( ! $counts ) {
				continue;
			}
			$header = $counts[0];
			if ( $header < 2 ) {
				continue;
			}
			$consistent = count(
				array_filter(
					$counts,
					static function ( $n ) use ( $header ) {
						return $n === $header;
					}
				)
			);
			// Prefer the delimiter whose records agree with the header most often, then the one with more columns.
			if ( $consistent > $best_ok || ( $consistent === $best_ok && $header > $best_cols ) ) {
				$best      = $delimiter;
				$best_cols = $header;
				$best_ok   = $consistent;
			}
		}
		return $best;
	}

	/**
	 * Delimiters a user may pick.
	 *
	 * @return string[]
	 */
	public static function choices(): array {
		return self::CANDIDATES;
	}
}
