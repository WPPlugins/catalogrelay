<?php
/**
 * WooCommerce feature compatibility declarations (CORE-FR-011).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Compat;

use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;

/**
 * Declares HPOS and block-checkout compatibility honestly, only when WooCommerce exists.
 */
final class Declarations {

	const FEATURES = array(
		'hpos'   => 'custom_order_tables',
		'blocks' => 'cart_checkout_blocks',
	);

	/**
	 * Declare compatibility. Each feature is declared as compatible or incompatible exactly as the descriptor says;
	 * features the descriptor does not mention are not declared at all.
	 *
	 * @param ProductDescriptor $d        Product.
	 * @param callable|null     $declarer Optional callable( string $feature, string $file, bool $compatible ) for tests.
	 * @return array Declared feature => bool.
	 */
	public static function declare( ProductDescriptor $d, ?callable $declarer = null ): array {
		if ( null === $declarer ) {
			$util = 'Automattic\WooCommerce\Utilities\FeaturesUtil';
			if ( ! class_exists( $util ) ) {
				return array(); // WooCommerce is absent: never call its API (AC-011-2).
			}
			$declarer = static function ( $feature, $file, $compatible ) use ( $util ) {
				$util::declare_compatibility( $feature, $file, $compatible );
			};
		}
		$declared = array();
		foreach ( self::FEATURES as $key => $feature ) {
			if ( ! array_key_exists( $key, $d->compat ) ) {
				continue;
			}
			$compatible = (bool) $d->compat[ $key ];
			call_user_func( $declarer, $feature, $d->file, $compatible );
			$declared[ $feature ] = $compatible;
		}
		return $declared;
	}
}
