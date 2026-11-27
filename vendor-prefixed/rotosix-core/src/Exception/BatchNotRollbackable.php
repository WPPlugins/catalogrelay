<?php
/**
 * A batch with rollbackable=false cannot be rolled back (AC-005-15).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Exception;

/**
 * A batch with rollbackable=false cannot be rolled back (AC-005-15).
 */
class BatchNotRollbackable extends \RuntimeException {
}
