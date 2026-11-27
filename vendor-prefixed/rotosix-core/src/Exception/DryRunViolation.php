<?php
/**
 * A write was attempted while a plan is being built (AC-004-1).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Exception;

/**
 * A write was attempted while a plan is being built (AC-004-1).
 */
class DryRunViolation extends \LogicException {
}
