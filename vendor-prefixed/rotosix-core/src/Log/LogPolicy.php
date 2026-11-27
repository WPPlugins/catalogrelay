<?php
/**
 * Per-product log policy.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Log;

use Rotosix\CatalogRelay\Vendor\Core\Exception\InvalidArgument;
use Rotosix\CatalogRelay\Vendor\Core\Loader\Schema;

/**
 * Immutable-by-convention value object returned by Logger::configure(). Pure value, never touches the database.
 */
final class LogPolicy {

	const DEFAULT_RETENTION_DAYS = 30;
	const DEFAULT_MAX_ROWS       = 1000000;
	const DEFAULT_RING_SAMPLE    = 50;

	/**
	 * Table suffix.
	 *
	 * @var string
	 */
	public $table = 'log';

	/**
	 * Retention in days: int or callable returning int.
	 *
	 * @var int|callable
	 */
	public $retentionDays = self::DEFAULT_RETENTION_DAYS;

	/**
	 * Row cap: int or callable returning int.
	 *
	 * @var int|callable
	 */
	public $maxRows = self::DEFAULT_MAX_ROWS;

	/**
	 * Whether the ring (row-count) cleanup is active.
	 *
	 * @var bool
	 */
	public $ring = true;

	/**
	 * Sampling denominator for the ring check on insert.
	 *
	 * @var int
	 */
	public $ringSample = self::DEFAULT_RING_SAMPLE;

	/**
	 * Appended columns: name => DDL fragment.
	 *
	 * @var array<string,string>
	 */
	public $columns = array();

	/**
	 * Whether same-dedup_key writes merge into one row.
	 *
	 * @var bool
	 */
	public $dedup = false;

	/**
	 * Optional callable( string $cell, string $column ): string replacing the default CSV escaping.
	 *
	 * @var callable|null
	 */
	public $csvEscape = null;

	/**
	 * Optional array( 'exporter' => callable, 'eraser' => callable ) with the WP privacy callback signatures, and
	 * 'columns' => array( appended column => label (string or callable returning one) ): personal columns that the
	 * library's exporter lists with the rows it finds and that its eraser empties.
	 *
	 * @var array
	 */
	public $privacy = array();

	/**
	 * Build a policy from Logger::configure() keys.
	 *
	 * @param array $cfg Configuration.
	 * @throws InvalidArgument On unknown keys or malformed values.
	 */
	public function __construct( array $cfg ) {
		$known = array( 'table', 'retention_days', 'max_rows', 'ring', 'ring_sample', 'columns', 'dedup', 'csv_escape', 'privacy' );
		foreach ( array_keys( $cfg ) as $key ) {
			if ( ! in_array( $key, $known, true ) ) {
				throw new InvalidArgument( sprintf( 'Unknown Logger::configure key "%s".', (string) $key ) );
			}
		}
		if ( isset( $cfg['table'] ) ) {
			if ( ! is_string( $cfg['table'] ) || ! preg_match( '/^[a-z][a-z0-9_]{0,39}$/', $cfg['table'] ) ) {
				throw new InvalidArgument( 'Logger::configure table must match [a-z][a-z0-9_]{0,39}.' );
			}
			$this->table = $cfg['table'];
		}
		foreach ( array(
			'retention_days' => 'retentionDays',
			'max_rows'       => 'maxRows',
		) as $key => $prop ) {
			if ( isset( $cfg[ $key ] ) ) {
				if ( ! is_int( $cfg[ $key ] ) && ! is_callable( $cfg[ $key ] ) ) {
					throw new InvalidArgument( sprintf( 'Logger::configure %s must be int or callable.', $key ) );
				}
				$this->$prop = $cfg[ $key ];
			}
		}
		if ( isset( $cfg['ring'] ) ) {
			$this->ring = (bool) $cfg['ring'];
		}
		if ( isset( $cfg['ring_sample'] ) ) {
			$this->ringSample = max( 1, (int) $cfg['ring_sample'] );
		}
		if ( isset( $cfg['dedup'] ) ) {
			$this->dedup = (bool) $cfg['dedup'];
		}
		if ( isset( $cfg['columns'] ) ) {
			$this->columns = self::validateColumns( (array) $cfg['columns'] );
		}
		if ( isset( $cfg['csv_escape'] ) ) {
			if ( ! is_callable( $cfg['csv_escape'] ) ) {
				throw new InvalidArgument( 'Logger::configure csv_escape must be callable.' );
			}
			$this->csvEscape = $cfg['csv_escape'];
		}
		if ( isset( $cfg['privacy'] ) ) {
			foreach ( (array) $cfg['privacy'] as $k => $cb ) {
				if ( 'columns' === $k ) {
					foreach ( (array) $cb as $name => $label ) {
						if ( ! isset( $this->columns[ $name ] ) || ( ! is_string( $label ) && ! is_callable( $label ) ) ) {
							throw new InvalidArgument( 'Logger::configure privacy columns must name appended columns and give each a label.' );
						}
					}
					continue;
				}
				if ( ! in_array( $k, array( 'exporter', 'eraser' ), true ) || ! is_callable( $cb ) ) {
					throw new InvalidArgument( 'Logger::configure privacy accepts callable exporter and eraser only.' );
				}
			}
			$this->privacy = (array) $cfg['privacy'];
		}
	}

	/**
	 * Validate appended columns.
	 *
	 * @param array $columns name => DDL.
	 * @return array<string,string>
	 * @throws InvalidArgument On bad names, reserved names or suspicious DDL.
	 */
	private static function validateColumns( array $columns ): array {
		foreach ( $columns as $name => $ddl ) {
			if ( ! is_string( $name ) || ! preg_match( '/^[a-z][a-z0-9_]{0,39}$/', $name ) ) {
				throw new InvalidArgument( 'Appended log column names must match [a-z][a-z0-9_]{0,39}.' );
			}
			if ( in_array( $name, Schema::logBaseColumns(), true ) ) {
				throw new InvalidArgument( sprintf( 'Appended log column "%s" collides with a base column.', $name ) );
			}
			if ( ! is_string( $ddl ) || '' === trim( $ddl ) || preg_match( '/[;\n\r]|--|\/\*|`/', $ddl ) ) {
				throw new InvalidArgument( sprintf( 'Invalid DDL fragment for appended log column "%s".', $name ) );
			}
		}
		return $columns;
	}

	/**
	 * Effective retention in days (always at least 1; callbacks that throw or return non-positive give the default).
	 *
	 * @return int
	 */
	public function retentionDays(): int {
		return $this->resolve( $this->retentionDays, self::DEFAULT_RETENTION_DAYS );
	}

	/**
	 * Effective row cap.
	 *
	 * @return int
	 */
	public function maxRows(): int {
		return $this->resolve( $this->maxRows, self::DEFAULT_MAX_ROWS );
	}

	/**
	 * Resolve an int-or-callable setting.
	 *
	 * @param int|callable $value   Configured value.
	 * @param int          $default Library default.
	 * @return int
	 */
	private function resolve( $value, int $default ): int {
		try {
			$n = is_callable( $value ) ? call_user_func( $value ) : $value;
		} catch ( \Throwable $e ) {
			return $default;
		}
		$n = is_numeric( $n ) ? (int) $n : 0;
		return $n > 0 ? $n : $default;
	}
}
