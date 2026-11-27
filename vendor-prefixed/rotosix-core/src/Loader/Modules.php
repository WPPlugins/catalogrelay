<?php
/**
 * Module map and dependency closure.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Loader;

use Rotosix\CatalogRelay\Vendor\Core\Exception\InvalidArgument;

/**
 * Knows which module ids exist, what they depend on and which class implements them.
 */
final class Modules {

	/**
	 * Module id => array( class, dependencies ). Classes that do not exist (yet) are skipped by the container.
	 */
	const MAP = array(
		'settings'  => array( 'Rotosix\CatalogRelay\Vendor\Core\Settings\SettingsModule', array() ),
		'log'       => array( 'Rotosix\CatalogRelay\Vendor\Core\Log\LogModule', array() ),
		'notify'    => array( 'Rotosix\CatalogRelay\Vendor\Core\Notify\NotifyModule', array( 'log' ) ),
		'jobs'      => array( 'Rotosix\CatalogRelay\Vendor\Core\Jobs\JobsModule', array( 'log' ) ),
		'plans'     => array( 'Rotosix\CatalogRelay\Vendor\Core\Plan\PlansModule', array( 'jobs' ) ),
		'ledger'    => array( 'Rotosix\CatalogRelay\Vendor\Core\Ledger\LedgerModule', array( 'jobs', 'log' ) ),
		'api'       => array( 'Rotosix\CatalogRelay\Vendor\Core\Api\ApiModule', array( 'settings' ) ),
		'cli'       => array( 'Rotosix\CatalogRelay\Vendor\Core\Api\CliModule', array() ),
		'compat'    => array( 'Rotosix\CatalogRelay\Vendor\Core\Compat\CompatModule', array() ),
		'lifecycle' => array( 'Rotosix\CatalogRelay\Vendor\Core\Lifecycle\LifecycleModule', array() ),
		'license'   => array( 'Rotosix\CatalogRelay\Vendor\Core\License\LicenseModule', array() ),
		'telemetry' => array( 'Rotosix\CatalogRelay\Vendor\Core\Telemetry\TelemetryModule', array() ),
	);

	/**
	 * Modules that are always loaded.
	 */
	const ALWAYS = array( 'compat', 'lifecycle' );

	/**
	 * Library tables created for each module (table suffix, unprefixed by product prefix).
	 * "log" is special: the log table name comes from the LogPolicy.
	 */
	const TABLES = array(
		'log'    => array( 'log' ),
		'jobs'   => array( 'jobs', 'job_items' ),
		'plans'  => array( 'plans', 'plan_ops' ),
		'ledger' => array( 'ledger_batches', 'ledger' ),
	);

	/**
	 * Resolve a declared module list into its dependency closure (stable order, always-on modules included).
	 *
	 * @param array $declared Declared module ids.
	 * @return string[]
	 * @throws InvalidArgument On unknown module id.
	 */
	public static function resolve( array $declared ): array {
		$out   = array();
		$queue = array_merge( array_values( $declared ), self::ALWAYS );
		while ( $queue ) {
			$id = array_shift( $queue );
			if ( ! isset( self::MAP[ $id ] ) ) {
				throw new InvalidArgument( sprintf( 'Unknown module "%s".', (string) $id ) );
			}
			if ( in_array( $id, $out, true ) ) {
				continue;
			}
			$out[] = $id;
			foreach ( self::MAP[ $id ][1] as $dep ) {
				$queue[] = $dep;
			}
		}
		// Stable order: follow the map order so dependents never load before dependencies.
		$ordered = array();
		foreach ( array_keys( self::MAP ) as $id ) {
			if ( in_array( $id, $out, true ) ) {
				$ordered[] = $id;
			}
		}
		return $ordered;
	}

	/**
	 * Instantiate module objects for a descriptor. Modules whose class does not exist yet (part B / reserved) are skipped.
	 * The "cli" module is only instantiated when WP-CLI is present.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return ModuleInterface[] Keyed by module id.
	 */
	public static function instantiate( ProductDescriptor $d ): array {
		$out = array();
		foreach ( $d->modules as $id ) {
			if ( 'cli' === $id && ! defined( 'WP_CLI' ) ) {
				continue;
			}
			$class = self::MAP[ $id ][0];
			if ( ! class_exists( $class ) ) {
				continue;
			}
			$out[ $id ] = new $class();
		}
		return $out;
	}
}
