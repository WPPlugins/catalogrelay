<?php
/**
 * Request context decisions shared by the modules.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Loader;

/**
 * Whether WP-Cron may run in the current request. Modules boot at plugins_loaded and register their cron and Action
 * Scheduler callbacks only where those can fire, so the front end stays free of them.
 */
final class RequestContext {

	/**
	 * Test override of ALTERNATE_WP_CRON (null = the constant).
	 *
	 * @var bool|null
	 */
	private static $alternate = null;

	/**
	 * Pretend ALTERNATE_WP_CRON is set or not. Honoured only when ROTOSIX_TESTING is defined.
	 *
	 * @param bool|null $on Value, or null for the real constant.
	 * @return void
	 */
	public static function assumeAlternateCron( ?bool $on ): void {
		self::$alternate = ( defined( 'ROTOSIX_TESTING' ) && ROTOSIX_TESTING ) ? $on : null;
	}

	/**
	 * A wp-cron.php request, or any request while ALTERNATE_WP_CRON is set: WordPress then runs the due events (and with
	 * them Action Scheduler's WP-Cron runner) inside the visitor's request after wp_loaded, long after the modules booted
	 * and before DOING_CRON is defined.
	 *
	 * @return bool
	 */
	public static function cronMayRun(): bool {
		if ( wp_doing_cron() ) {
			return true;
		}
		return null !== self::$alternate ? self::$alternate : ( defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON );
	}
}
