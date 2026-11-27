<?php
/**
 * A problem found in a row.
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Pipeline;

/**
 * Error (the row is not written) or warning (the row is written, the user is told). The detail names fields and rules,
 * never cell values (P09-NFR-007).
 */
final class Issue {

	const ERROR   = 'error';
	const WARNING = 'warning';

	/**
	 * Code.
	 *
	 * @var string
	 */
	public $code;

	/**
	 * Severity.
	 *
	 * @var string
	 */
	public $severity;

	/**
	 * Detail: field names or rule names.
	 *
	 * @var string
	 */
	public $detail;

	/**
	 * Constructor.
	 *
	 * @param string $code     Code.
	 * @param string $severity Severity.
	 * @param string $detail   Detail.
	 */
	public function __construct( string $code, string $severity, string $detail = '' ) {
		$this->code     = $code;
		$this->severity = $severity;
		$this->detail   = mb_substr( $detail, 0, 200, 'UTF-8' ); // By characters: a cut inside a character makes wpdb refuse the row.
	}

	/**
	 * Error.
	 *
	 * @param string $code   Code.
	 * @param string $detail Detail.
	 * @return self
	 */
	public static function error( string $code, string $detail = '' ): self {
		return new self( $code, self::ERROR, $detail );
	}

	/**
	 * Warning.
	 *
	 * @param string $code   Code.
	 * @param string $detail Detail.
	 * @return self
	 */
	public static function warning( string $code, string $detail = '' ): self {
		return new self( $code, self::WARNING, $detail );
	}
}
