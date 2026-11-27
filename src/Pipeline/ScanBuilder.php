<?php
/**
 * Resumable scan of the whole file (P09-FR-010, FR-011, design 5.5).
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Pipeline;

use Rotosix\CatalogRelay\Files\CsvReader;
use Rotosix\CatalogRelay\Job\JobParams;

/**
 * Reads every record once, parses it and stores an 18 byte record at a position derived from the row number. Because the
 * position is fixed, repeating a step after a crash rewrites the same bytes: the scan can be interrupted at any time.
 * Files: scan-<format>-<key>.bin (records), .pos (next row and offset), .attrs (attributes of rows that have a SKU), .done.
 */
final class ScanBuilder {

	/**
	 * Base path of the scan files of a job.
	 *
	 * @param JobParams $p Params.
	 * @return string
	 */
	public static function base( JobParams $p ): string {
		return dirname( $p->path() ) . '/scan-' . ScanState::FORMAT . '-' . $p->scanKey();
	}

	/**
	 * Whether the scan is complete.
	 *
	 * @param JobParams $p Params.
	 * @return bool
	 */
	public static function ready( JobParams $p ): bool {
		return is_file( self::base( $p ) . '.done' );
	}

	/**
	 * Progress: rows scanned so far.
	 *
	 * @param JobParams $p Params.
	 * @return int
	 */
	public static function scanned( JobParams $p ): int {
		if ( self::ready( $p ) ) {
			return $p->rows();
		}
		$pos = self::readPos( self::base( $p ) );
		return max( 0, $pos['row'] - 2 );
	}

	/**
	 * Position file.
	 *
	 * @param string $base Base path.
	 * @return array {row, off}
	 */
	private static function readPos( string $base ): array {
		if ( is_file( $base . '.pos' ) ) {
			$d = json_decode( (string) file_get_contents( $base . '.pos' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( is_array( $d ) && isset( $d['row'], $d['off'] ) ) {
				return array(
					'row' => (int) $d['row'],
					'off' => (int) $d['off'],
				);
			}
		}
		return array(
			'row' => 2,
			'off' => -1,
		);
	}

	/**
	 * Scan for at most $budget seconds.
	 *
	 * @param JobParams $p      Params.
	 * @param float     $budget Seconds.
	 * @return bool Whether the scan is complete.
	 * @throws \RuntimeException When the scan files cannot be written (the job fails rather than run without the file rules).
	 */
	public static function advance( JobParams $p, float $budget = 4.0 ): bool {
		$base = self::base( $p );
		if ( is_file( $base . '.done' ) ) {
			return true;
		}
		$pos = self::readPos( $base );
		if ( $pos['off'] < 0 ) {
			$pos['off'] = $p->headerEnd();
		}
		$reader = new CsvReader( $p->path(), $p->delimiter() );
		$reader->seek( $pos['off'] );
		$start = $pos['row'];
		$buf   = '';
		$attrs = '';
		$row   = $pos['row'];
		$off   = $pos['off'];
		$t0    = microtime( true );
		$eof   = false;
		$bad   = 0;
		while ( true ) {
			$rec = $reader->read();
			if ( null === $rec ) {
				$eof = true;
				break;
			}
			if ( $rec['blank'] ) {
				$buf .= str_repeat( "\0", ScanState::REC );
			} else {
				$ctx  = RowParser::parse( $rec['cells'], $row, $rec['off'], $p );
				$buf .= self::encode( $ctx );
				if ( $ctx->errors ) {
					++$bad;
				}
				// The attributes a variable row (or a row without type that updates a variable product) gives its product.
				if ( '' !== $ctx->sku() && ( 'variable' === $ctx->type || ( '' === $ctx->type && AttributeBuilder::given( $ctx ) ) ) ) {
					$names  = array();
					$values = array();
					$global = array();
					foreach ( $ctx->attrs as $a ) {
						if ( '' !== $a['name'] ) {
							$cmp            = AttributeBuilder::cmp( $a['name'] );
							$names[]        = $a['name'];
							$values[ $cmp ] = array_slice( $a['values'], 0, 200 );
							$global[ $cmp ] = ! empty( $a['global'] );
						}
					}
					$attrs .= (string) wp_json_encode(
						array(
							's' => bin2hex( ScanState::hash( $ctx->sku() ) ),
							'r' => $row,
							'a' => $names,
							'v' => $values,
							'g' => $global,
						)
					) . "\n";
				}
			}
			++$row;
			$off = $rec['next'];
			if ( microtime( true ) - $t0 >= $budget ) {
				break;
			}
		}
		// A failed write stops here, before .pos moves on: the step is repeated (its records rewrite the same bytes, its
		// attribute lines are appended again and the first line of a row wins).
		$ok = self::write( $base . '.bin', $buf, ( $start - 2 ) * ScanState::REC );
		if ( $ok && '' !== $attrs ) {
			// Starts with a line break: a line cut short by an earlier failed append cannot swallow the first line.
			$ok = false !== file_put_contents( $base . '.attrs', "\n" . $attrs, FILE_APPEND ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		if ( ! $ok ) {
			throw new \RuntimeException( 'The scan of the import file could not be written (is the disk full?).' );
		}
		file_put_contents(
			$base . '.pos',
			(string) wp_json_encode(
				array(
					'row' => $row,
					'off' => $off,
				)
			)
		); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( $eof ) {
			file_put_contents(
				$base . '.done',
				(string) wp_json_encode(
					array(
						'rows' => $row - 2,
						'bad'  => $bad,
					)
				)
			); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			return true;
		}
		return false;
	}

	/**
	 * Binary record of a row.
	 *
	 * @param RowContext $ctx Parsed row.
	 * @return string
	 */
	private static function encode( RowContext $ctx ): string {
		$type = $ctx->type;
		if ( '' === $type ) {
			$type = '' !== $ctx->parent ? 'variation' : 'simple';
		}
		$map  = array(
			'simple'    => ScanState::T_SIMPLE,
			'variable'  => ScanState::T_VARIABLE,
			'variation' => ScanState::T_VARIATION,
			'external'  => ScanState::T_EXTERNAL,
		);
		$code = $map[ $type ] ?? ScanState::T_OTHER;
		return chr( $code ) . chr( $ctx->errors ? 1 : 0 ) . ScanState::hash( $ctx->sku() ) . ScanState::hash( $ctx->text( 'global_unique_id' ) );
	}

	/**
	 * Write bytes at a position (creating the file when needed).
	 *
	 * @param string $path Path.
	 * @param string $data Bytes.
	 * @param int    $at   Position.
	 * @return bool Whether every byte was written.
	 */
	private static function write( string $path, string $data, int $at ): bool {
		if ( '' === $data ) {
			return is_file( $path ) || false !== file_put_contents( $path, '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		$fh = fopen( $path, is_file( $path ) ? 'r+b' : 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $fh ) {
			return false;
		}
		$ok = 0 === fseek( $fh, $at ) && strlen( $data ) === fwrite( $fh, $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		return fclose( $fh ) && $ok; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	}
}
