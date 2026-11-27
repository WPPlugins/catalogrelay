<?php
/**
 * Result of applying a row.
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Pipeline;

/**
 * Receipt kinds: c created, u updated, n unchanged, s skipped, f failed. The receipt is stored in job_items.result_ref
 * as "<kind>:<product id>[:<parent id>]" and the per-kind counts are derived from it.
 */
final class RowResult {

	const CREATED   = 'c';
	const UPDATED   = 'u';
	const UNCHANGED = 'n';
	const SKIPPED   = 's';
	const FAILED    = 'f';

	/**
	 * Kind.
	 *
	 * @var string
	 */
	public $kind = self::UNCHANGED;

	/**
	 * Product id.
	 *
	 * @var int
	 */
	public $productId = 0;

	/**
	 * Parent id (variations).
	 *
	 * @var int
	 */
	public $parentId = 0;

	/**
	 * Code (skip, failure).
	 *
	 * @var string
	 */
	public $code = '';

	/**
	 * Detail.
	 *
	 * @var string
	 */
	public $detail = '';

	/**
	 * Names of the changed fields.
	 *
	 * @var string
	 */
	public $fields = '';

	/**
	 * Warnings.
	 *
	 * @var Issue[]
	 */
	public $warnings = array();

	/**
	 * Build.
	 *
	 * @param string $kind      Kind.
	 * @param int    $productId Product id.
	 * @param int    $parentId  Parent id.
	 * @return self
	 */
	public static function of( string $kind, int $productId = 0, int $parentId = 0 ): self {
		$r            = new self();
		$r->kind      = $kind;
		$r->productId = $productId;
		$r->parentId  = $parentId;
		return $r;
	}

	/**
	 * Skipped.
	 *
	 * @param string $code   Code.
	 * @param string $detail Detail.
	 * @return self
	 */
	public static function skipped( string $code, string $detail = '' ): self {
		$r         = new self();
		$r->kind   = self::SKIPPED;
		$r->code   = $code;
		$r->detail = $detail;
		return $r;
	}

	/**
	 * Failed.
	 *
	 * @param string $code   Code.
	 * @param string $detail Detail.
	 * @return self
	 */
	public static function failed( string $code, string $detail = '' ): self {
		$r         = new self();
		$r->kind   = self::FAILED;
		$r->code   = $code;
		$r->detail = $detail;
		return $r;
	}

	/**
	 * Receipt for job_items.result_ref.
	 *
	 * @return string
	 */
	public function ref(): string {
		$ref = $this->kind . ':' . $this->productId;
		if ( $this->parentId > 0 ) {
			$ref .= ':' . $this->parentId;
		}
		return $ref;
	}
}
