<?php
/**
 * Snapshot adapter: regular and sale price (P09-FR-005, FR-012).
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Ledger;

use Rotosix\CatalogRelay\Vendor\Core\Exception\RestoreFailed;
use Rotosix\CatalogRelay\Vendor\Core\Ledger\SnapshotFingerprintInterface;
use Rotosix\CatalogRelay\Vendor\Core\Plan\DryRunGuard;
use Rotosix\CatalogRelay\Vendor\Core\Plan\Fingerprint;

/**
 * Reference: product id. Only the two declared price fields are captured and fingerprinted.
 */
final class PriceAdapter implements SnapshotFingerprintInterface {

	const ID = 'catalogrelay.price';

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * Capabilities.
	 *
	 * @return string[]
	 */
	public function capabilities(): array {
		return array( 'capture', 'fingerprint', 'restore' );
	}

	/**
	 * Declared fields of the current state.
	 *
	 * @param \WC_Product $p Product.
	 * @return array
	 */
	public static function fields( \WC_Product $p ): array {
		return array(
			'reg'  => ProductSnapshot::dec( $p->get_regular_price( 'edit' ) ),
			'sale' => ProductSnapshot::dec( $p->get_sale_price( 'edit' ) ),
		);
	}

	/**
	 * Snapshot.
	 *
	 * @param string $ref Product id.
	 * @return array|null
	 */
	public function capture( string $ref ): ?array {
		$p = ProductSnapshot::load( $ref );
		return $p ? array(
			'reg'  => (string) $p->get_regular_price( 'edit' ),
			'sale' => (string) $p->get_sale_price( 'edit' ),
		) : null;
	}

	/**
	 * Fingerprint.
	 *
	 * @param string $ref Product id.
	 * @return string|null
	 */
	public function fingerprint( string $ref ): ?string {
		$p = ProductSnapshot::load( $ref );
		return $p ? Fingerprint::of( self::fields( $p ) ) : null;
	}

	/**
	 * Fingerprint of a snapshot.
	 *
	 * @param array $snapshot Snapshot.
	 * @return string
	 */
	public function fingerprintOf( array $snapshot ): string {
		return Fingerprint::of(
			array(
				'reg'  => ProductSnapshot::dec( (string) ( $snapshot['reg'] ?? '' ) ),
				'sale' => ProductSnapshot::dec( (string) ( $snapshot['sale'] ?? '' ) ),
			)
		);
	}

	/**
	 * Restore the old prices.
	 *
	 * @param string $ref      Product id.
	 * @param array  $snapshot Snapshot.
	 * @return void
	 * @throws RestoreFailed When the product is gone.
	 */
	public function restore( string $ref, array $snapshot ): void {
		DryRunGuard::assertWritable( 'PriceAdapter::restore' );
		$p = ProductSnapshot::load( $ref );
		if ( ! $p || ! $snapshot ) {
			throw new RestoreFailed( 'Product ' . $ref . ' cannot be restored.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the message is returned as JSON or escaped on render, never echoed raw.
		}
		$p->set_regular_price( (string) ( $snapshot['reg'] ?? '' ) );
		$p->set_sale_price( (string) ( $snapshot['sale'] ?? '' ) );
		$p->save();
		ProductSnapshot::syncParent( $p );
	}
}
