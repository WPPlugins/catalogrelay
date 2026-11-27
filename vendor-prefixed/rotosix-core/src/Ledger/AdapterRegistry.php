<?php
/**
 * Registered snapshot adapters.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Ledger;

use Rotosix\CatalogRelay\Vendor\Core\Exception\InvalidArgument;
use Rotosix\CatalogRelay\Vendor\Core\Loader\Container;
use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;

/**
 * Adapters by product and id. Registration validates the declared capabilities so a product cannot silently skip conflict
 * detection (AC-005-9).
 */
final class AdapterRegistry {

	const REQUIRED = array( 'capture', 'fingerprint', 'restore' );

	/**
	 * Adapters.
	 *
	 * @var array<string,array<string,SnapshotAdapterInterface>>
	 */
	private static $adapters = array();

	/**
	 * Register an adapter for the bound product.
	 *
	 * @param SnapshotAdapterInterface $adapter Adapter.
	 * @return void
	 * @throws InvalidArgument When the adapter is incomplete.
	 */
	public static function register( SnapshotAdapterInterface $adapter ): void {
		self::registerFor( Container::requireCurrent(), $adapter );
	}

	/**
	 * Register an adapter for a product.
	 *
	 * @param ProductDescriptor        $d       Product.
	 * @param SnapshotAdapterInterface $adapter Adapter.
	 * @return void
	 * @throws InvalidArgument When the adapter is incomplete.
	 */
	public static function registerFor( ProductDescriptor $d, SnapshotAdapterInterface $adapter ): void {
		$id = $adapter->id();
		if ( '' === $id || strlen( $id ) > 40 ) {
			throw new InvalidArgument( 'A snapshot adapter id must be 1-40 characters.' );
		}
		$caps   = $adapter->capabilities();
		$needed = self::REQUIRED;
		if ( $adapter instanceof QuarantineAdapterInterface ) {
			$needed = array_merge( $needed, array( 'quarantine', 'release', 'purge' ) );
		}
		foreach ( $needed as $cap ) {
			if ( ! in_array( $cap, $caps, true ) ) {
				throw new InvalidArgument( sprintf( 'Snapshot adapter "%s" does not declare the "%s" capability; refusing to register it.', $id, $cap ) );
			}
		}
		self::$adapters[ $d->id ][ $id ] = $adapter;
	}

	/**
	 * Look up an adapter.
	 *
	 * @param ProductDescriptor $d  Product.
	 * @param string            $id Adapter id.
	 * @return SnapshotAdapterInterface|null
	 */
	public static function get( ProductDescriptor $d, string $id ): ?SnapshotAdapterInterface {
		return self::$adapters[ $d->id ][ $id ] ?? null;
	}

	/**
	 * Forget adapters (tests).
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$adapters = array();
	}
}
