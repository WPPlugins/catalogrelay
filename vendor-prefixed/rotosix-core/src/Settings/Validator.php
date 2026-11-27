<?php
/**
 * Field validation.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Settings;

/**
 * Validates and normalises one submitted field value against its declaration.
 */
final class Validator {

	/**
	 * Validate a raw value.
	 *
	 * @param array $field Field declaration.
	 * @param mixed $raw   Submitted value.
	 * @param array $all   Candidate value tree for cross-field validators (see validateAll()).
	 * @return array {mixed value, string|null error}
	 */
	public static function validate( array $field, $raw, array $all = array() ): array {
		$type = $field['type'] ?? 'text';
		if ( 'checkbox' === $type ) {
			$value = ! empty( $raw ) && 'false' !== $raw;
			return self::custom( $field, $value, $all );
		}
		if ( is_array( $raw ) ) {
			return array( null, __( 'Invalid value.', 'catalogrelay' ) );
		}
		$raw = (string) $raw;
		// Secrets and "raw" fields are kept exactly as typed (a signing secret, percent-encoded paths): the text
		// sanitizers would silently rewrite them (strip "%xx" octets, tags, whitespace).
		$keep = ! empty( $field['secret'] ) || ! empty( $field['raw'] );
		switch ( $type ) {
			case 'textarea':
				$value = $keep ? self::plain( $raw, true ) : sanitize_textarea_field( $raw );
				break;
			case 'number':
			case 'url':
			case 'email':
			case 'select':
				$value = trim( $raw );
				break;
			default:
				$value = $keep ? self::plain( $raw, false ) : sanitize_text_field( $raw );
		}
		if ( null === $value ) {
			return array( null, __( 'This value contains characters that are not allowed.', 'catalogrelay' ) );
		}
		if ( '' === $value ) {
			if ( ! empty( $field['required'] ) ) {
				return array( null, __( 'This field is required.', 'catalogrelay' ) );
			}
			return self::custom( $field, 'number' === $type ? ( $field['default'] ?? '' ) : '', $all, true );
		}
		if ( isset( $field['maxlength'] ) && mb_strlen( $value, 'UTF-8' ) > (int) $field['maxlength'] ) {
			/* translators: %d: maximum length */
			return array( null, sprintf( __( 'Use at most %d characters.', 'catalogrelay' ), (int) $field['maxlength'] ) );
		}
		switch ( $type ) {
			case 'number':
				$result = self::number( $field, $value );
				if ( null !== $result[1] ) {
					return $result;
				}
				$value = $result[0];
				break;
			case 'url':
				$parts = wp_parse_url( $value );
				// A URL that esc_url_raw() would change (quotes, angle brackets...) is refused, not stored as typed.
				if ( false === filter_var( $value, FILTER_VALIDATE_URL ) || ! is_array( $parts ) || ! in_array( $parts['scheme'] ?? '', array( 'http', 'https' ), true ) || esc_url_raw( $value ) !== $value ) {
					return array( null, __( 'Enter a valid URL (http or https).', 'catalogrelay' ) );
				}
				break;
			case 'email':
				if ( false === filter_var( $value, FILTER_VALIDATE_EMAIL ) || sanitize_email( $value ) !== $value ) {
					return array( null, __( 'Enter a valid email address.', 'catalogrelay' ) );
				}
				break;
			case 'select':
				$options = isset( $field['options'] ) ? ( is_callable( $field['options'] ) ? (array) call_user_func( $field['options'] ) : (array) $field['options'] ) : array();
				if ( ! array_key_exists( $value, $options ) && ! in_array( $value, array_map( 'strval', array_keys( $options ) ), true ) ) {
					return array( null, __( 'Choose one of the available options.', 'catalogrelay' ) );
				}
				break;
		}
		return self::custom( $field, $value, $all );
	}

	/**
	 * Validate several submitted fields together. Cross-field validators get the complete candidate tree (the base
	 * values with every submitted value applied), so a rule that reads a sibling field sees that field's new value
	 * whether the sibling is validated before or after it, or was left empty.
	 *
	 * @param array $fields Field declarations keyed by id (must contain every key of $input).
	 * @param array $input  Raw submitted values keyed by field id.
	 * @param array $base   Value tree the submission applies to (defaults + saved values).
	 * @return array {array<string,mixed> values, array<string,string> errors}
	 */
	public static function validateAll( array $fields, array $input, array $base ): array {
		// Pass 1: type checks and normalisation only (product callbacks left out) to build the candidate tree.
		$tree = $base;
		foreach ( $input as $id => $raw ) {
			$plain = $fields[ $id ];
			unset( $plain['validate'] );
			list( $value, $error ) = self::validate( $plain, $raw );
			if ( null === $error ) {
				$tree = Dot::set( $tree, (string) $id, $value );
			}
		}
		// Pass 2: full validation of every field against that tree.
		$values = array();
		$errors = array();
		foreach ( $input as $id => $raw ) {
			list( $value, $error ) = self::validate( $fields[ $id ], $raw, $tree );
			if ( null !== $error ) {
				$errors[ $id ] = $error;
				continue;
			}
			$values[ $id ] = $value;
		}
		return array( $values, $errors );
	}

	/**
	 * Numeric validation with min/max.
	 *
	 * @param array  $field Field.
	 * @param string $value Trimmed input.
	 * @return array {int|float|null, string|null}
	 */
	private static function number( array $field, string $value ): array {
		// "1e400" is numeric but infinite (and casts to int 0); whole numbers must also fit an int.
		$f = (float) $value;
		if ( ! is_numeric( $value ) || ! is_finite( $f ) || ( empty( $field['float'] ) && abs( $f ) >= PHP_INT_MAX ) ) {
			return array( null, __( 'Enter a number.', 'catalogrelay' ) );
		}
		if ( empty( $field['float'] ) && floor( $f ) !== $f ) {
			return array( null, __( 'Enter a whole number.', 'catalogrelay' ) );
		}
		$n   = ! empty( $field['float'] ) ? $f : (int) $value;
		$min = $field['min'] ?? null;
		$max = $field['max'] ?? null;
		if ( null !== $min && null !== $max && ( $n < $min || $n > $max ) ) {
			/* translators: 1: minimum, 2: maximum */
			return array( null, sprintf( __( 'Enter a value between %1$s and %2$s.', 'catalogrelay' ), $min, $max ) );
		}
		if ( null !== $min && $n < $min ) {
			/* translators: %s: minimum */
			return array( null, sprintf( __( 'Enter a value of %s or more.', 'catalogrelay' ), $min ) );
		}
		if ( null !== $max && $n > $max ) {
			/* translators: %s: maximum */
			return array( null, sprintf( __( 'Enter a value of %s or less.', 'catalogrelay' ), $max ) );
		}
		return array( $n, null );
	}

	/**
	 * A value kept as typed: refused (null) when it is not valid UTF-8 or contains control characters (line breaks and
	 * tabs are allowed in multi-line values).
	 *
	 * @param string $raw   Submitted text.
	 * @param bool   $lines Multi-line value.
	 * @return string|null
	 */
	private static function plain( string $raw, bool $lines ): ?string {
		if ( '' !== $raw && '' === wp_check_invalid_utf8( $raw ) ) {
			return null;
		}
		return preg_match( $lines ? '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/' : '/[\x00-\x1F\x7F]/', $raw ) ? null : $raw;
	}

	/**
	 * Run the product's validate callback.
	 *
	 * @param array $field Field.
	 * @param mixed $value Normalised value.
	 * @param array $all   All values.
	 * @param bool  $empty Whether the value is the empty fallback (callbacks skipped).
	 * @return array {value, error}
	 */
	private static function custom( array $field, $value, array $all, bool $empty = false ): array {
		if ( ! $empty && isset( $field['validate'] ) && is_callable( $field['validate'] ) ) {
			$error = call_user_func( $field['validate'], $value, $all );
			if ( is_string( $error ) && '' !== $error ) {
				return array( null, $error );
			}
		}
		return array( $value, null );
	}
}
