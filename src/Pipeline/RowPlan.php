<?php
/**
 * What a row will do.
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Pipeline;

use Rotosix\CatalogRelay\Mapping\FieldValue;

/**
 * Decision of the planner. The writer executes it, the dry run only reports it, so the preview and the import agree.
 */
final class RowPlan {

	const CREATE    = 'create';
	const UPDATE    = 'update';
	const UNCHANGED = 'unchanged';
	const SKIP      = 'skip';
	const FAIL      = 'fail';

	/**
	 * Kind.
	 *
	 * @var string
	 */
	public $kind = self::UNCHANGED;

	/**
	 * Product type of the row.
	 *
	 * @var string
	 */
	public $type = 'simple';

	/**
	 * Existing product (update, unchanged).
	 *
	 * @var \WC_Product|null
	 */
	public $product = null;

	/**
	 * Parent product id (variations).
	 *
	 * @var int
	 */
	public $parentId = 0;

	/**
	 * Parent exists only in the file so far (dry run).
	 *
	 * @var bool
	 */
	public $virtualParent = false;

	/**
	 * Fields to write.
	 *
	 * @var array<string,FieldValue>
	 */
	public $set = array();

	/**
	 * Changes: {f, old, new}.
	 *
	 * @var array[]
	 */
	public $changes = array();

	/**
	 * Warnings.
	 *
	 * @var Issue[]
	 */
	public $warnings = array();

	/**
	 * Code of a skip or failure.
	 *
	 * @var string
	 */
	public $code = '';

	/**
	 * Detail of a skip or failure.
	 *
	 * @var string
	 */
	public $detail = '';

	/**
	 * Variation attribute values: key => value.
	 *
	 * @var array<string,string>
	 */
	public $varAttrs = array();

	/**
	 * Values to append to the parent's attributes: name => values.
	 *
	 * @var array<string,string[]>
	 */
	public $parentAdd = array();

	/**
	 * Parent attributes the variation uses that are not yet used for variations: names.
	 *
	 * @var string[]
	 */
	public $parentFlag = array();

	/**
	 * Whether the attribute set of the product changes.
	 *
	 * @var bool
	 */
	public $attrsChanged = false;

	/**
	 * Image URLs to download after the product is saved.
	 *
	 * @var string[]
	 */
	public $images = array();

	/**
	 * How the product was matched.
	 *
	 * @var string
	 */
	public $via = '';

	/**
	 * Failure.
	 *
	 * @param string $code   Code.
	 * @param string $detail Detail.
	 * @return self
	 */
	public static function fail( string $code, string $detail = '' ): self {
		$p         = new self();
		$p->kind   = self::FAIL;
		$p->code   = $code;
		$p->detail = $detail;
		return $p;
	}

	/**
	 * Skip.
	 *
	 * @param string $code   Code.
	 * @param string $detail Detail.
	 * @return self
	 */
	public static function skip( string $code, string $detail = '' ): self {
		$p         = new self();
		$p->kind   = self::SKIP;
		$p->code   = $code;
		$p->detail = $detail;
		return $p;
	}

	/**
	 * Names of the changed fields.
	 *
	 * @return string
	 */
	public function fieldNames(): string {
		$names = array_map(
			static function ( $c ) {
				return $c['f'];
			},
			$this->changes
		);
		return mb_substr( implode( ',', $names ), 0, 190, 'UTF-8' ); // By characters: job_rows.fields is varchar(190).
	}
}
