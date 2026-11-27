<?php
/**
 * Typed access to the four shared contract hooks.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Loader;

/**
 * Thin wrappers so library code never spells hook names by hand.
 */
final class SharedHooks {

	/**
	 * Load the contract constants (idempotent).
	 *
	 * @return void
	 */
	public static function load(): void {
		require_once dirname( __DIR__, 2 ) . '/contracts/shared-hooks.php';
	}

	/**
	 * Ask whether an outbound alert (email or webhook) is allowed.
	 *
	 * @param string $channel  "email" or "webhook".
	 * @param string $product  Product id.
	 * @param string $alert_key Alert key.
	 * @param bool   $exempt   Product declares the alert as not affected by neutralisation.
	 * @return bool
	 */
	public static function allowOutbound( string $channel, string $product, string $alert_key, bool $exempt = false ): bool {
		self::load();
		$context = array(
			'channel'   => $channel,
			'product'   => $product,
			'alert_key' => $alert_key,
			'exempt'    => $exempt,
		);
		return false !== apply_filters( ROTOSIX_HOOK_ALLOW_OUTBOUND, true, $context );
	}

	/**
	 * All registered maintenance cron hook names.
	 *
	 * @return string[]
	 */
	public static function maintenanceHooks(): array {
		self::load();
		$hooks = apply_filters( ROTOSIX_HOOK_MAINTENANCE_HOOKS, array() );
		return is_array( $hooks ) ? array_values( array_unique( array_filter( array_map( 'strval', $hooks ) ) ) ) : array();
	}
}
