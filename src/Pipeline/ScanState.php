<?php
/**
 * Whole-file facts for the row validators (P09-FR-010, design 5.5).
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Pipeline;

use Rotosix\CatalogRelay\Job\JobParams;

/**
 * Loaded from the scan files: for every row its type, a "has a parse error" flag, a hash of its SKU and of its GTIN. Gives
 * duplicate SKUs and GTINs, children that precede their parent and the attributes of parents that are in the file.
 */
final class ScanState {

	const REC = 18;

	/**
	 * Format of the scan files (part of their name: a scan written by an older version is never read, it is made again).
	 * 2: GTIN hash instead of the parent hash, hashes folded like the database compares SKUs, global flags in .attrs.
	 */
	const FORMAT = 2;

	const T_BLANK     = 0;
	const T_SIMPLE    = 1;
	const T_VARIABLE  = 2;
	const T_VARIATION = 3;
	const T_EXTERNAL  = 4;
	const T_OTHER     = 5;

	const NONE = "\0\0\0\0\0\0\0\0";

	/**
	 * Instances by scan key.
	 *
	 * @var array<string,self>
	 */
	private static $cache = array();

	/**
	 * Raw records.
	 *
	 * @var string
	 */
	private $bin = '';

	/**
	 * First row of every SKU hash.
	 *
	 * @var array<string,int>
	 */
	private $first = array();

	/**
	 * First row of every GTIN hash.
	 *
	 * @var array<string,int>
	 */
	private $firstGtin = array();

	/**
	 * Attributes of the first row of a SKU: sku hash (hex) => {names, values: cmp => values, global: cmp => bool}.
	 *
	 * @var array<string,array>
	 */
	private $attrs = array();

	/**
	 * Whether the scan files exist (false: validators skip the file-level rules).
	 *
	 * @var bool
	 */
	public $available = false;

	/**
	 * Empty state (no file-level knowledge).
	 *
	 * @return self
	 */
	public static function none(): self {
		return new self();
	}

	/**
	 * Load the scan of a job's file.
	 *
	 * @param JobParams $p Params.
	 * @return self
	 */
	public static function load( JobParams $p ): self {
		$key = $p->ref() . '|' . $p->scanKey();
		if ( isset( self::$cache[ $key ] ) ) {
			return self::$cache[ $key ];
		}
		$state = new self();
		$base  = ScanBuilder::base( $p );
		$done  = is_file( $base . '.done' ) ? json_decode( (string) file_get_contents( $base . '.done' ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( is_array( $done ) && is_file( $base . '.bin' ) ) {
			$state->bin = (string) file_get_contents( $base . '.bin' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$len        = strlen( $state->bin );
			// A short file (a write that failed) would silently turn the file-level rules off for the rows it lacks.
			$state->available = $len >= (int) ( $done['rows'] ?? 0 ) * self::REC;
			for ( $o = 0, $row = 2; $state->available && $o + self::REC <= $len; $o += self::REC, $row++ ) {
				if ( self::T_BLANK === ord( $state->bin[ $o ] ) ) {
					continue;
				}
				$sku = substr( $state->bin, $o + 2, 8 );
				if ( self::NONE !== $sku && ! isset( $state->first[ $sku ] ) ) {
					$state->first[ $sku ] = $row;
				}
				$gtin = substr( $state->bin, $o + 10, 8 );
				if ( self::NONE !== $gtin && ! isset( $state->firstGtin[ $gtin ] ) ) {
					$state->firstGtin[ $gtin ] = $row;
				}
			}
			if ( $state->available && is_file( $base . '.attrs' ) ) {
				foreach ( (array) file( $base . '.attrs', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) as $line ) {
					$d = json_decode( $line, true );
					// Only the line of a SKU's first row counts (a later row with the same SKU fails as a duplicate).
					if ( is_array( $d ) && isset( $d['s'], $d['a'], $d['r'] ) && (int) $d['r'] === $state->firstRow( (string) hex2bin( (string) $d['s'] ) ) ) {
						$state->attrs[ (string) $d['s'] ] = array(
							'names'  => array_map( 'strval', (array) $d['a'] ),
							'values' => (array) ( $d['v'] ?? array() ),
							'global' => (array) ( $d['g'] ?? array() ),
						);
					}
				}
			}
		}
		self::$cache = array( $key => $state ); // One file at a time: a large file's state is tens of megabytes.
		return $state;
	}

	/**
	 * Forget cached states (tests).
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$cache = array();
	}

	/**
	 * Hash of a SKU, parent reference or GTIN as stored in the scan. Case and accents are folded the way the database
	 * compares SKUs (WooCommerce's SKU lookup and uniqueness check use the table's case- and accent-insensitive
	 * collation): two SKUs that find the same product are the same SKU here too.
	 *
	 * @param string $value SKU / parent reference / GTIN.
	 * @return string 8 raw bytes, or eight zero bytes for an empty value.
	 */
	public static function hash( string $value ): string {
		$value = trim( $value );
		if ( '' === $value ) {
			return self::NONE;
		}
		if ( function_exists( 'remove_accents' ) ) {
			$value = remove_accents( $value, 'en_US' ); // A fixed locale: de_DE would turn ä into ae, the database does not.
		}
		return substr( sha1( function_exists( 'mb_strtolower' ) ? mb_strtolower( $value, 'UTF-8' ) : strtolower( $value ), true ), 0, 8 );
	}

	/**
	 * Record of a row.
	 *
	 * @param int $row Row number (data rows start at 2).
	 * @return array|null {type, bad}
	 */
	public function record( int $row ): ?array {
		$o = ( $row - 2 ) * self::REC;
		if ( $row < 2 || $o + self::REC > strlen( $this->bin ) ) {
			return null;
		}
		return array(
			'type' => ord( $this->bin[ $o ] ),
			'bad'  => (bool) ( ord( $this->bin[ $o + 1 ] ) & 1 ),
		);
	}

	/**
	 * First row that uses a SKU hash (0 when none).
	 *
	 * @param string $skuHash 8 raw bytes.
	 * @return int
	 */
	public function firstRow( string $skuHash ): int {
		return $this->first[ $skuHash ] ?? 0;
	}

	/**
	 * First row that uses a GTIN hash (0 when none).
	 *
	 * @param string $gtinHash 8 raw bytes.
	 * @return int
	 */
	public function firstGtinRow( string $gtinHash ): int {
		return $this->firstGtin[ $gtinHash ] ?? 0;
	}

	/**
	 * Attributes the first row of a SKU gives its product: {names, values: cmp => values, global: cmp => bool}.
	 *
	 * @param string $skuHash 8 raw bytes.
	 * @return array|null
	 */
	public function parentAttributeSet( string $skuHash ): ?array {
		return $this->attrs[ bin2hex( $skuHash ) ] ?? null;
	}
}
