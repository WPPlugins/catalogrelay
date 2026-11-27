<?php
/**
 * Plugin Name:       CatalogRelay Safe Importer for WooCommerce
 * Plugin URI:        https://wordpress.org/plugins/catalogrelay/
 * Description:       Imports WooCommerce product CSV files safely: bad rows are found before anything is written, an interrupted import resumes where it stopped, only failed rows are retried, and a finished import can be rolled back without undoing the stock your customers already bought.
 * Version:           0.2.0
 * Requires at least: 7.0
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            Rotosix
 * Author URI:        https://profiles.wordpress.org/rotosix/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       catalogrelay
 * Domain Path:       /languages
 * WC requires at least: 10.0
 * WC tested up to:   11.1
 *
 * @package Rotosix\CatalogRelay
 */

use Rotosix\CatalogRelay\Plugin;
use Rotosix\CatalogRelay\Vendor\Core\Compat\Gate;
use Rotosix\CatalogRelay\Vendor\Core\Loader\Bootstrap;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Vendored library first: the version gate lives inside it and has no other dependency.
require_once __DIR__ . '/vendor-prefixed/autoload.php';

spl_autoload_register(
	static function ( $class ) {
		$prefix = 'Rotosix\\CatalogRelay\\';
		if ( 0 !== strncmp( $class, $prefix, strlen( $prefix ) ) ) {
			return;
		}
		$file = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_file( $file ) ) {
			require $file;
		}
	}
);

Plugin::init( __FILE__ );

register_activation_hook(
	__FILE__,
	static function ( $network_wide ) {
		Gate::onActivation( __FILE__, Plugin::requirements() );
		Plugin::activate( (bool) $network_wide );
	}
);

register_deactivation_hook(
	__FILE__,
	static function ( $network_deactivating ) {
		Plugin::deactivate( (bool) $network_deactivating );
	}
);

if ( Gate::onLoad( Plugin::loadRequirements() ) ) {
	return;
}

add_action(
	'plugins_loaded',
	static function () {
		Bootstrap::register( Plugin::descriptor() );
	},
	1
);
add_action( 'plugins_loaded', array( Plugin::class, 'boot' ), 11 );
