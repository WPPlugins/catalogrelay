<?php
/**
 * Environment gate for plugin main files.
 *
 * Deliberately self-contained and written in old PHP syntax: a plugin main file requires this file BEFORE its
 * autoloader exists, so it must never depend on any other library class and must parse on very old PHP versions
 * (no scalar type hints, no nullable types).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Compat;

/**
 * Checks PHP / WordPress / WooCommerce minimums.
 *
 * Requirements array: name (display name), php, wp, woo (minimum versions, optional), woo_required (bool).
 */
final class Gate {

	/**
	 * Detect unmet requirements.
	 *
	 * @param array      $req Requirements.
	 * @param array|null $env Optional override for tests: php, wp, woo (null = WooCommerce not installed).
	 * @return array List of array( code, required, actual ); empty when everything is fine.
	 */
	public static function failures( $req, $env = null ) {
		$out    = array();
		$php    = is_array( $env ) && isset( $env['php'] ) ? $env['php'] : PHP_VERSION;
		$wp     = is_array( $env ) && array_key_exists( 'wp', $env ) ? $env['wp'] : $GLOBALS['wp_version'];
		$woo    = null;
		$has_wc = false;
		if ( is_array( $env ) && array_key_exists( 'woo', $env ) ) {
			$woo    = $env['woo'];
			$has_wc = null !== $woo;
		} elseif ( defined( 'WC_VERSION' ) ) {
			$woo    = WC_VERSION;
			$has_wc = true;
		}
		if ( ! empty( $req['php'] ) && version_compare( $php, $req['php'], '<' ) ) {
			$out[] = array( 'php', $req['php'], $php );
		}
		if ( ! empty( $req['wp'] ) && version_compare( self::release( $wp ), $req['wp'], '<' ) ) {
			$out[] = array( 'wp', $req['wp'], $wp );
		}
		if ( ! empty( $req['woo_required'] ) && ! $has_wc ) {
			$out[] = array( 'woo_missing', isset( $req['woo'] ) ? $req['woo'] : '', '' );
		} elseif ( $has_wc && ! empty( $req['woo'] ) && version_compare( $woo, $req['woo'], '<' ) ) {
			$out[] = array( 'woo', $req['woo'], $woo );
		}
		return $out;
	}

	/**
	 * A WordPress version without its -alpha, -beta, -RC or -src suffix, as WordPress compares it with a plugin's
	 * "Requires at least" (is_wp_version_compatible()): 7.0-RC1 meets a 7.0 requirement.
	 *
	 * @param string $version Version.
	 * @return string
	 */
	public static function release( $version ) {
		$parts = explode( '-', (string) $version );
		return $parts[0];
	}

	/**
	 * Human-readable messages (translated at call time, so call this after init only).
	 *
	 * @param array $req      Requirements.
	 * @param array $failures Output of failures().
	 * @return array
	 */
	public static function messages( $req, $failures ) {
		$name = isset( $req['name'] ) ? $req['name'] : 'This plugin';
		$out  = array();
		foreach ( $failures as $f ) {
			if ( 'php' === $f[0] ) {
				/* translators: 1: plugin name, 2: required PHP, 3: current PHP */
				$out[] = sprintf( __( '%1$s requires PHP %2$s or newer (this site runs %3$s).', 'catalogrelay' ), $name, $f[1], $f[2] );
			} elseif ( 'wp' === $f[0] ) {
				/* translators: 1: plugin name, 2: required WordPress, 3: current WordPress */
				$out[] = sprintf( __( '%1$s requires WordPress %2$s or newer (this site runs %3$s).', 'catalogrelay' ), $name, $f[1], $f[2] );
			} elseif ( 'woo_missing' === $f[0] ) {
				/* translators: %s: plugin name */
				$out[] = sprintf( __( '%s requires WooCommerce to be installed and active.', 'catalogrelay' ), $name );
			} else {
				/* translators: 1: plugin name, 2: required WooCommerce, 3: current WooCommerce */
				$out[] = sprintf( __( '%1$s requires WooCommerce %2$s or newer (this site runs %3$s).', 'catalogrelay' ), $name, $f[1], $f[2] );
			}
		}
		return $out;
	}

	/**
	 * Call from the activation hook: block activation with a clear message and a back link.
	 *
	 * @param string     $plugin_file Absolute main file path.
	 * @param array      $req         Requirements.
	 * @param array|null $env         Test override, see failures().
	 * @return void
	 */
	public static function onActivation( $plugin_file, $req, $env = null ) {
		$failures = self::failures( $req, $env );
		if ( ! $failures ) {
			return;
		}
		if ( function_exists( 'deactivate_plugins' ) ) {
			deactivate_plugins( plugin_basename( $plugin_file ) );
		}
		$html = '<p>' . implode( '</p><p>', array_map( 'esc_html', self::messages( $req, $failures ) ) ) . '</p>';
		wp_die( $html, esc_html__( 'Plugin could not be activated', 'catalogrelay' ), array( 'back_link' => true ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
	}

	/**
	 * Call from the main file when loading: returns true when the plugin must not load (an admin notice is queued).
	 *
	 * @param array      $req Requirements.
	 * @param array|null $env Test override, see failures().
	 * @return bool True when blocked: the main file must return immediately.
	 */
	public static function onLoad( $req, $env = null ) {
		$failures = self::failures( $req, $env );
		if ( ! $failures ) {
			return false;
		}
		add_action(
			'admin_notices',
			static function () use ( $req, $failures ) {
				if ( ! current_user_can( 'activate_plugins' ) ) {
					return;
				}
				foreach ( Gate::messages( $req, $failures ) as $message ) {
					echo '<div class="notice notice-error"><p>' . esc_html( $message ) . '</p></div>';
				}
			}
		);
		return true;
	}
}
