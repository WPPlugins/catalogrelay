<?php
/**
 * One parsed CSV row.
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Pipeline;

use Rotosix\CatalogRelay\Mapping\FieldValue;

/**
 * The mapped, parsed cells of a row plus the row's position in the file.
 */
final class RowContext {

	/**
	 * Row number (header = 1).
	 *
	 * @var int
	 */
	public $row = 0;

	/**
	 * Byte offset of the record in the normalized file.
	 *
	 * @var int
	 */
	public $offset = 0;

	/**
	 * Raw cells.
	 *
	 * @var array
	 */
	public $cells = array();

	/**
	 * Parsed values by field key.
	 *
	 * @var array<string,FieldValue>
	 */
	public $values = array();

	/**
	 * Attributes by number: name, values (string[]), visible (bool|null), global (bool|null), default.
	 *
	 * @var array<int,array>
	 */
	public $attrs = array();

	/**
	 * Parse errors.
	 *
	 * @var Issue[]
	 */
	public $errors = array();

	/**
	 * Main product type from the Type column ('' when not given).
	 *
	 * @var string
	 */
	public $type = '';

	/**
	 * Parent reference: SKU, or "id:N".
	 *
	 * @var string
	 */
	public $parent = '';

	/**
	 * Row key.
	 *
	 * @var string
	 */
	public $rowKey = '';

	/**
	 * Whether this row was started before and interrupted (only then is the unindexed row key lookup worth its cost).
	 *
	 * @var bool
	 */
	public $replay = false;

	/**
	 * Value of a field (unset when not mapped).
	 *
	 * @param string $key Field.
	 * @return FieldValue
	 */
	public function value( string $key ): FieldValue {
		return $this->values[ $key ] ?? FieldValue::unset();
	}

	/**
	 * Text value of a field or ''.
	 *
	 * @param string $key Field.
	 * @return string
	 */
	public function text( string $key ): string {
		$v = $this->value( $key );
		return FieldValue::VALUE === $v->kind ? (string) $v->value : '';
	}

	/**
	 * Normalized SKU (trimmed).
	 *
	 * @return string
	 */
	public function sku(): string {
		return $this->text( 'sku' );
	}

	/**
	 * Row ID or 0.
	 *
	 * @return int
	 */
	public function id(): int {
		return (int) $this->text( 'id' );
	}
}
