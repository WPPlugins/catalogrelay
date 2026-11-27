<?php
/**
 * Encoding detection (P09-FR-001).
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Files;

/**
 * Detects UTF-8, UTF-8 with BOM, UTF-16LE (with BOM) and Windows-1252 from the first bytes of a file.
 */
final class EncodingDetector {

	const UTF8        = 'UTF-8';
	const UTF8_BOM    = 'UTF-8-BOM';
	const UTF16LE     = 'UTF-16LE';
	const CP1252      = 'Windows-1252';
	const UNSUPPORTED = 'unsupported';

	/**
	 * Encodings a user may pick in the preview.
	 *
	 * @return string[]
	 */
	public static function choices(): array {
		return array( self::UTF8, self::UTF8_BOM, self::UTF16LE, self::CP1252 );
	}

	/**
	 * Detect the encoding of a file from its first bytes (64 KB are enough).
	 *
	 * @param string $head  First bytes.
	 * @param bool   $whole Whether $head is the whole file (then its end cannot cut a character).
	 * @return string One of the constants; UNSUPPORTED for UTF-16BE, UTF-32 and binary content.
	 */
	public static function detect( string $head, bool $whole = false ): string {
		if ( 0 === strncmp( $head, "\xFF\xFE\x00\x00", 4 ) || 0 === strncmp( $head, "\x00\x00\xFE\xFF", 4 ) ) {
			return self::UNSUPPORTED; // UTF-32.
		}
		if ( 0 === strncmp( $head, "\xEF\xBB\xBF", 3 ) ) {
			return self::UTF8_BOM;
		}
		if ( 0 === strncmp( $head, "\xFF\xFE", 2 ) ) {
			return self::UTF16LE;
		}
		if ( 0 === strncmp( $head, "\xFE\xFF", 2 ) ) {
			return self::UNSUPPORTED; // UTF-16BE.
		}
		if ( false !== strpos( $head, "\0" ) ) {
			return self::UNSUPPORTED; // Binary or UTF-16 without BOM.
		}
		return self::validUtf8Prefix( $head, ! $whole ) ? self::UTF8 : self::CP1252;
	}

	/**
	 * Whether the text is valid UTF-8. When the buffer may end inside a character ($cut), an incomplete multi-byte
	 * sequence at the very end is ignored; nothing else is.
	 *
	 * @param string $s   Text.
	 * @param bool   $cut Whether the buffer may have cut a character at its end.
	 * @return bool
	 */
	public static function validUtf8Prefix( string $s, bool $cut = true ): bool {
		if ( $cut ) {
			$s = (string) substr( $s, 0, strlen( $s ) - self::incompleteTail( $s ) );
		}
		return 1 === preg_match( '//u', $s );
	}

	/**
	 * Length of an incomplete UTF-8 sequence at the end of a buffer: a lead byte followed by fewer continuation bytes
	 * than it needs (0 to 3).
	 *
	 * @param string $s Bytes.
	 * @return int
	 */
	public static function incompleteTail( string $s ): int {
		$len = strlen( $s );
		for ( $i = 1; $i <= 3 && $i <= $len; $i++ ) {
			$b = ord( $s[ $len - $i ] );
			if ( $b < 0x80 ) {
				return 0;
			}
			if ( $b >= 0xC0 ) {
				$need = $b >= 0xF0 ? 4 : ( $b >= 0xE0 ? 3 : 2 );
				return $i < $need ? $i : 0;
			}
		}
		return 0;
	}

	/**
	 * Whether the first bytes look like a spreadsheet or archive instead of text (XLSX, XLS, ZIP).
	 *
	 * @param string $head First bytes.
	 * @return bool
	 */
	public static function looksLikeSpreadsheet( string $head ): bool {
		return 0 === strncmp( $head, "PK\x03\x04", 4 ) || 0 === strncmp( $head, "\xD0\xCF\x11\xE0", 4 );
	}
}
