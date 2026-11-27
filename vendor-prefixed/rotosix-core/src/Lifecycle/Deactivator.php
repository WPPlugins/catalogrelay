<?php
/**
 * Deactivation handling.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Lifecycle;

use Rotosix\CatalogRelay\Vendor\Core\Loader\Modules;
use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;

/**
 * Clears this product's scheduled hooks and transients. Tables and options are kept (AC-010-8).
 */
final class Deactivator {

	/**
	 * Seconds a network deactivation may spend on the other sites (the rest keep their events until the uninstall).
	 */
	const NETWORK_BUDGET_S = 10;

	/**
	 * Deactivate. WordPress runs the deactivation hook once, on the current site, even for a network deactivation, so
	 * then the other sites of the network are cleaned here as well.
	 *
	 * @param ProductDescriptor $d            Product.
	 * @param bool              $network_wide Network deactivation.
	 * @return void
	 */
	public static function deactivate( ProductDescriptor $d, bool $network_wide = false ): void {
		self::deactivateSite( $d );
		if ( ! $network_wide || ! is_multisite() ) {
			return;
		}
		$current  = get_current_blog_id();
		$deadline = microtime( true ) + self::NETWORK_BUDGET_S;
		$ids      = get_sites(
			array(
				'fields'     => 'ids',
				'number'     => 0,
				'network_id' => get_current_network_id(),
			)
		);
		foreach ( $ids as $blog_id ) {
			if ( (int) $blog_id === $current ) {
				continue;
			}
			if ( microtime( true ) >= $deadline ) {
				break;
			}
			switch_to_blog( (int) $blog_id );
			try {
				self::deactivateSite( $d );
			} catch ( \Throwable $e ) {
				unset( $e ); // Best effort: one broken site must not stop the deactivation.
			} finally {
				restore_current_blog();
			}
		}
	}

	/**
	 * Clean the current site: the modules' cron events and the product's own (uninstall manifest "cron"), pending job
	 * actions and transients.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 */
	private static function deactivateSite( ProductDescriptor $d ): void {
		global $wpdb;
		$hooks = isset( $d->uninstall['cron'] ) ? (array) $d->uninstall['cron'] : array();
		foreach ( Modules::instantiate( $d ) as $module ) {
			$hooks = array_merge( $hooks, array_keys( $module->cronEvents( $d ) ) );
		}
		foreach ( array_unique( $hooks ) as $hook ) {
			wp_clear_scheduled_hook( (string) $hook );
		}
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			$suppress = $wpdb->suppress_errors( true ); // A site of a network may not have Action Scheduler's tables yet.
			try {
				as_unschedule_all_actions( $d->prefix . 'job_run', null, $d->prefix . 'jobs' ); // null = any arguments: array() would only match actions without arguments.
			} catch ( \Throwable $e ) {
				unset( $e ); // Action Scheduler not ready: the watchdog or uninstall handles leftovers.
			} finally {
				$wpdb->suppress_errors( $suppress );
			}
		}
		foreach ( array( '_transient_', '_transient_timeout_', '_site_transient_', '_site_transient_timeout_' ) as $head ) {
			$like = $wpdb->esc_like( $head . $d->prefix ) . '%';
			if ( is_multisite() && 0 === strpos( $head, '_site_' ) ) {
				// Network-wide transients live in sitemeta.
				$names = $wpdb->get_col( $wpdb->prepare( 'SELECT meta_key FROM %i WHERE site_id = %d AND meta_key LIKE %s', $wpdb->sitemeta, get_current_network_id(), $like ) );
				foreach ( $names as $name ) {
					delete_site_option( $name );
				}
				continue;
			}
			$names = $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $like ) );
			foreach ( $names as $name ) {
				delete_option( $name ); // Through the API so object-cache copies are dropped too.
			}
		}
	}
}
