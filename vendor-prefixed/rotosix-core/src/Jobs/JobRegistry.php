<?php
/**
 * Registered job types.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Jobs;

use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;

/**
 * Job types by product id and type id.
 */
final class JobRegistry {

	/**
	 * Types.
	 *
	 * @var array<string,array<string,JobTypeInterface>>
	 */
	private static $types = array();

	/**
	 * Register a type.
	 *
	 * @param ProductDescriptor $d    Product.
	 * @param JobTypeInterface  $type Type.
	 * @return void
	 */
	public static function register( ProductDescriptor $d, JobTypeInterface $type ): void {
		self::$types[ $d->id ][ $type->type() ] = $type;
	}

	/**
	 * Look up a type.
	 *
	 * @param ProductDescriptor $d    Product.
	 * @param string            $type Type id.
	 * @return JobTypeInterface|null
	 */
	public static function get( ProductDescriptor $d, string $type ): ?JobTypeInterface {
		return self::$types[ $d->id ][ $type ] ?? null;
	}

	/**
	 * Forget everything (tests).
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$types = array();
	}
}
