<?php
/**
 * Per-product runtime container.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Loader;

use Rotosix\CatalogRelay\Vendor\Core\Log\Logger;

/**
 * Boots the declared modules at plugins_loaded priority 10.
 */
final class Container {

	/**
	 * Booted products by id.
	 *
	 * @var array<string,ProductDescriptor>
	 */
	private static $products = array();

	/**
	 * Whether tables are ready by product id.
	 *
	 * @var array<string,bool>
	 */
	private static $ready = array();

	/**
	 * The product the static facades (JobEngine, Ledger, ...) act on: the last one booted or bound.
	 *
	 * @var ProductDescriptor|null
	 */
	private static $current = null;

	/**
	 * Boot a product once.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 */
	public static function boot( ProductDescriptor $d ): void {
		if ( isset( self::$products[ $d->id ] ) ) {
			return;
		}
		self::$products[ $d->id ] = $d;
		self::$current            = $d;
		self::$ready[ $d->id ]    = Migrator::ensure( $d );
		Logger::bind( $d, self::$ready[ $d->id ] );
		foreach ( Modules::instantiate( $d ) as $module ) {
			$module->boot( $d );
		}
	}

	/**
	 * Whether the tables of a booted product are ready (false on the front end while a migration is pending).
	 *
	 * @param string $id Plugin id.
	 * @return bool
	 */
	public static function tablesReady( string $id ): bool {
		return self::$ready[ $id ] ?? false;
	}

	/**
	 * Descriptor of a booted product.
	 *
	 * @param string $id Plugin id.
	 * @return ProductDescriptor|null
	 */
	public static function product( string $id ): ?ProductDescriptor {
		return self::$products[ $id ] ?? null;
	}

	/**
	 * Make a product the target of the static facades (done automatically by boot()).
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 */
	public static function bind( ProductDescriptor $d ): void {
		self::$current = $d;
	}

	/**
	 * Product the facades act on (falls back to the logger binding).
	 *
	 * @return ProductDescriptor|null
	 */
	public static function current(): ?ProductDescriptor {
		return self::$current ? self::$current : Logger::descriptor();
	}

	/**
	 * Like current() but fails loudly when no product is bound.
	 *
	 * @return ProductDescriptor
	 * @throws \LogicException When no product has been booted.
	 */
	public static function requireCurrent(): ProductDescriptor {
		$d = self::current();
		if ( null === $d ) {
			throw new \LogicException( 'No product is bound: call Bootstrap::register() and let plugins_loaded run first.' );
		}
		return $d;
	}

	/**
	 * Forget booted products (tests).
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$products = array();
		self::$ready    = array();
		self::$current  = null;
	}
}
