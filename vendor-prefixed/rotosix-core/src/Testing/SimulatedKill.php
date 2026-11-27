<?php
/**
 * Simulated process death for fault injection.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Testing;

/**
 * Thrown by a fault point to emulate "the process died here". The engines never catch it and never run their
 * clean-up for it, so the database is left exactly as a kill -9 would leave it.
 */
class SimulatedKill extends \Error {
}
