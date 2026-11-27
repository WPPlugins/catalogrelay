<?php
/**
 * Three-state cell value (P09-FR-006): not given, explicit clear, or a value.
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Mapping;

/**
 * An empty cell means "do not touch" and never zeroes a field; clearing needs the literal [clear].
 */
final class FieldValue {

	const UNSET = 'unset';
	const CLEAR = 'clear';
	const VALUE = 'value';
	const ERROR = 'error';

	/**
	 * Kind.
	 *
	 * @var string
	 */
	public $kind = self::UNSET;

	/**
	 * Normalized value (VALUE only).
	 *
	 * @var string|null
	 */
	public $value = null;

	/**
	 * Error code (ERROR only).
	 *
	 * @var string|null
	 */
	public $error = null;

	/**
	 * Not given.
	 *
	 * @return self
	 */
	public static function unset(): self {
		return new self();
	}

	/**
	 * Explicit clear.
	 *
	 * @return self
	 */
	public static function clear(): self {
		$v       = new self();
		$v->kind = self::CLEAR;
		return $v;
	}

	/**
	 * A value.
	 *
	 * @param string $value Value.
	 * @return self
	 */
	public static function of( string $value ): self {
		$v        = new self();
		$v->kind  = self::VALUE;
		$v->value = $value;
		return $v;
	}

	/**
	 * A parse error.
	 *
	 * @param string $code Error code.
	 * @return self
	 */
	public static function error( string $code ): self {
		$v        = new self();
		$v->kind  = self::ERROR;
		$v->error = $code;
		return $v;
	}

	/**
	 * Parse a plain text cell.
	 *
	 * @param string $raw Cell.
	 * @return self
	 */
	public static function text( string $raw ): self {
		$t = trim( $raw );
		if ( '' === $t ) {
			return self::unset();
		}
		if ( '[clear]' === strtolower( $t ) ) {
			return self::clear();
		}
		return self::of( $t );
	}

	/**
	 * Whether the cell asks for a write.
	 *
	 * @return bool
	 */
	public function isSet(): bool {
		return self::VALUE === $this->kind || self::CLEAR === $this->kind;
	}
}
