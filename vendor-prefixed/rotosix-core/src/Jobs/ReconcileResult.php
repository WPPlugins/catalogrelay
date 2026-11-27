<?php
/**
 * Reconcile outcomes.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Jobs;

/**
 * Return values of JobTypeInterface::reconcile().
 */
final class ReconcileResult {

	const APPLIED       = 1;
	const NOT_APPLIED   = 2;
	const INDETERMINATE = 3;
}
