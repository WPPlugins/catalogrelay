<?php
/**
 * Outcome of matching.
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Pipeline;

/**
 * The matched product id (0 = none), the rule that matched and an error code when the keys disagree.
 */
final class MatchResult {

	/**
	 * Product id.
	 *
	 * @var int
	 */
	public $id = 0;

	/**
	 * Rule: id, sku, gtin or ''.
	 *
	 * @var string
	 */
	public $via = '';

	/**
	 * Error code or ''.
	 *
	 * @var string
	 */
	public $error = '';
}
