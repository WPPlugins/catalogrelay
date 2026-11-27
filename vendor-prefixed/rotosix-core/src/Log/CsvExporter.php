<?php
/**
 * CSV export.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Log;

use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;

/**
 * Streams the log as UTF-8 CSV with BOM, in keyset batches (constant memory), with formula-injection protection.
 */
final class CsvExporter {

	const BATCH = 1000;

	/**
	 * Default cell escaping: a leading = + - @ tab or CR gets a leading apostrophe.
	 *
	 * @param string $cell Cell text.
	 * @return string
	 */
	public static function escape( string $cell ): string {
		if ( '' !== $cell && false !== strpos( "=+-@\t\r", $cell[0] ) ) {
			return "'" . $cell;
		}
		return $cell;
	}

	/**
	 * Escape a cell using the product callback when provided.
	 *
	 * @param LogPolicy $policy Policy.
	 * @param mixed     $value  Raw value.
	 * @param string    $column Column name.
	 * @return string
	 */
	public static function cell( LogPolicy $policy, $value, string $column ): string {
		$cell = null === $value ? '' : (string) $value;
		return $policy->csvEscape ? (string) call_user_func( $policy->csvEscape, $cell, $column ) : self::escape( $cell );
	}

	/**
	 * Header row.
	 *
	 * @param LogPolicy $policy Policy.
	 * @return string[]
	 */
	public static function columns( LogPolicy $policy ): array {
		return array_merge(
			array( 'id', 'ts_utc', 'product', 'level', 'actor_type', 'actor_id', 'object_type', 'object_id', 'action', 'job_id', 'context' ),
			array_keys( $policy->columns )
		);
	}

	/**
	 * Write the CSV to a stream.
	 *
	 * @param resource          $stream  Writable stream.
	 * @param ProductDescriptor $d       Product.
	 * @param array             $filters Filters as in LogRepository::search().
	 * @param bool              $bom     Emit a UTF-8 BOM.
	 * @return int Rows written (excluding the header).
	 */
	public static function write( $stream, ProductDescriptor $d, array $filters = array(), bool $bom = true ): int {
		global $wpdb;
		$policy = $d->logPolicy();
		$cols   = self::columns( $policy );
		if ( $bom ) {
			fwrite( $stream, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- streaming export.
		}
		self::put( $stream, $cols );
		$after      = 0;
		$count      = 0;
		$batch_size = 0;
		do {
			$rows = LogRepository::batchAfter( $d, $filters, $after, self::BATCH );
			foreach ( $rows as $row ) {
				$row['product'] = $d->id;
				$out            = array();
				foreach ( $cols as $col ) {
					$out[] = self::cell( $policy, $row[ $col ] ?? '', $col );
				}
				self::put( $stream, $out );
				$after = (int) $row['id'];
				++$count;
			}
			$batch_size = count( $rows );
			if ( self::BATCH !== $batch_size && '' !== (string) $wpdb->last_error ) {
				// A failed query reads as an empty batch: say so instead of ending like a complete file.
				self::put( $stream, array( '# ' . __( 'Export incomplete: a database error stopped it.', 'catalogrelay' ) ) );
			}
		} while ( self::BATCH === $batch_size );
		return $count;
	}

	/**
	 * Send the export as a download (admin-post handler body).
	 *
	 * @param ProductDescriptor $d       Product.
	 * @param array             $filters Filters.
	 * @return void
	 */
	public static function download( ProductDescriptor $d, array $filters = array() ): void {
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 0 ); // A large log takes longer than max_execution_time; a cut-off file looks complete.
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $d->id . '-log-' . gmdate( 'Ymd-His' ) . '.csv' ) . '"' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming export.
		self::write( $out, $d, $filters );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	}

	/**
	 * Write one CSV row without PHP's escape character quirk.
	 *
	 * @param resource $stream Stream.
	 * @param array    $row    Cells.
	 * @return void
	 */
	private static function put( $stream, array $row ): void {
		fputcsv( $stream, $row, ',', '"', '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fputcsv -- streaming export.
	}
}
