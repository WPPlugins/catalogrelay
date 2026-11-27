<?php
/**
 * Snapshot adapter: stock, restored by delta (P09-FR-012, design 6.5).
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Ledger;

use Rotosix\CatalogRelay\Vendor\Core\Exception\RestoreFailed;
use Rotosix\CatalogRelay\Vendor\Core\Ledger\SnapshotFingerprintInterface;
use Rotosix\CatalogRelay\Vendor\Core\Log\Logger;
use Rotosix\CatalogRelay\Vendor\Core\Plan\DryRunGuard;
use Rotosix\CatalogRelay\Vendor\Core\Plan\Fingerprint;

/**
 * The fingerprint deliberately leaves out the quantity: orders that reduce stock after the import must not turn the
 * product into a conflict. A restore therefore moves the stock by (value before the import - value written by the import),
 * with wc_update_product_stock() (an atomic SQL increase/decrease that does not lose a concurrent order), clamped at zero.
 */
final class StockAdapter implements SnapshotFingerprintInterface {

	const ID = 'catalogrelay.stock';

	/**
	 * Product meta that carries the id of the batch whose stock write is in effect. It is part of the fingerprint, so
	 * "the import wrote stock" and "the rollback restored it" are different fingerprints even though the quantity is not
	 * fingerprinted: a rollback that is killed after it moved the stock can then tell on resume that the row is done, and
	 * never moves the stock a second time.
	 */
	const MARKER = '_catalogrelay_stock_applied';

	/**
	 * Values the import is about to write, registered by the writer before the snapshot: ref => {qty, manage}.
	 *
	 * @var array<int|string,array>
	 */
	private static $planned = array();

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
	 * Register what the import will write (read by capture()).
	 *
	 * @param int      $ref    Product id.
	 * @param bool     $manage Stock managed after the write.
	 * @param int|null $qty    Quantity after the write.
	 * @return void
	 */
	public static function plan( int $ref, bool $manage, ?int $qty ): void {
		self::$planned[ (string) $ref ] = array(
			'manage' => $manage,
			'qty'    => $qty,
		);
	}

	/**
	 * Take what was registered for a product but not read by capture(): the product already had its snapshot in the
	 * batch (an earlier write of the same product), so the registered values are what this write made.
	 *
	 * @param int $ref Product id.
	 * @return array|null {manage, qty}
	 */
	public static function takePlan( int $ref ): ?array {
		$plan = self::$planned[ (string) $ref ] ?? null;
		unset( self::$planned[ (string) $ref ] );
		return $plan;
	}

	/**
	 * Forget planned values (tests).
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$planned = array();
	}

	/**
	 * Declared fields of a product.
	 *
	 * @param \WC_Product $p Product.
	 * @return array
	 */
	public static function fields( \WC_Product $p ): array {
		return self::declared( (bool) $p->get_manage_stock( 'edit' ), (string) $p->get_stock_status( 'edit' ), (string) $p->get_meta( self::MARKER, true, 'edit' ) );
	}

	/**
	 * Declared fields of a state.
	 *
	 * @param bool   $manage Stock managed.
	 * @param string $status Stock status.
	 * @param string $marker Marker.
	 * @return array
	 */
	private static function declared( bool $manage, string $status, string $marker ): array {
		return array(
			'manage' => $manage,
			'status' => $manage ? '' : $status,
			'marker' => $marker,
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
		if ( ! $p ) {
			return null;
		}
		$plan = self::$planned[ $ref ] ?? null;
		unset( self::$planned[ $ref ] );
		$qty = $p->get_stock_quantity( 'edit' );
		return array(
			'manage'       => (bool) $p->get_manage_stock( 'edit' ),
			'qty'          => null === $qty ? null : (int) $qty,
			'status'       => (string) $p->get_stock_status( 'edit' ),
			'backorders'   => (string) $p->get_backorders( 'edit' ),
			'marker'       => (string) $p->get_meta( self::MARKER, true, 'edit' ),
			'after_manage' => $plan ? (bool) $plan['manage'] : (bool) $p->get_manage_stock( 'edit' ),
			'after_qty'    => $plan ? $plan['qty'] : ( null === $qty ? null : (int) $qty ),
		);
	}

	/**
	 * Fingerprint (without the quantity).
	 *
	 * @param string $ref Product id.
	 * @return string|null
	 */
	public function fingerprint( string $ref ): ?string {
		$p = ProductSnapshot::load( $ref );
		return $p ? Fingerprint::of( self::fields( $p ) ) : null;
	}

	/**
	 * Fingerprint of a snapshot (must not call capture(), which takes the registered plan).
	 *
	 * @param array $snapshot Snapshot.
	 * @return string
	 */
	public function fingerprintOf( array $snapshot ): string {
		return Fingerprint::of( self::declared( (bool) ( $snapshot['manage'] ?? false ), (string) ( $snapshot['status'] ?? '' ), (string) ( $snapshot['marker'] ?? '' ) ) );
	}

	/**
	 * Restore by delta; fall back to the absolute snapshot when the import changed the managed flag. The backorders setting
	 * is put back too: with the quantity it decides the stock status of a managed product, which WooCommerce derives on
	 * save. The library runs restore() in one database transaction, so the stock move, the marker and the rest commit
	 * together (a process that dies in between leaves none of them); a transaction of its own here would end that one.
	 *
	 * @param string $ref      Product id.
	 * @param array  $snapshot Snapshot.
	 * @return void
	 * @throws RestoreFailed When the product is gone.
	 */
	public function restore( string $ref, array $snapshot ): void {
		DryRunGuard::assertWritable( 'StockAdapter::restore' );
		$p = ProductSnapshot::load( $ref );
		if ( ! $p || ! $snapshot ) {
			throw new RestoreFailed( 'Product ' . $ref . ' cannot be restored.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the message is returned as JSON or escaped on render, never echoed raw.
		}
		$snap_manage  = (bool) ( $snapshot['manage'] ?? false );
		$after_manage = (bool) ( $snapshot['after_manage'] ?? $snap_manage );
		$this->restoreMarker( $p, $snapshot );
		if ( isset( $snapshot['backorders'] ) && '' !== (string) $snapshot['backorders'] ) {
			$p->set_backorders( (string) $snapshot['backorders'] );
		}
		if ( $snap_manage && $after_manage && $p->get_manage_stock( 'edit' ) ) {
			$this->restoreDelta( $p, $snapshot, $ref );
		} else {
			// The import switched stock management on or off, or the product stopped managing its stock after the import (a
			// forced restore): put the old state back in absolute terms.
			$p->set_manage_stock( $snap_manage );
			$p->set_stock_quantity( $snap_manage ? ( $snapshot['qty'] ?? 0 ) : null );
			if ( ! $snap_manage && ! empty( $snapshot['status'] ) ) {
				$p->set_stock_status( (string) $snapshot['status'] );
			}
			$p->save();
		}
		ProductSnapshot::syncParent( $p );
	}

	/**
	 * Put the marker back to what it was before the import.
	 *
	 * @param \WC_Product $p        Product.
	 * @param array       $snapshot Snapshot.
	 * @return void
	 */
	private function restoreMarker( \WC_Product $p, array $snapshot ): void {
		$old = (string) ( $snapshot['marker'] ?? '' );
		if ( '' === $old ) {
			$p->delete_meta_data( self::MARKER );
		} else {
			$p->update_meta_data( self::MARKER, $old );
		}
	}

	/**
	 * Move the stock by the import's own delta.
	 *
	 * @param \WC_Product $p        Product, with the marker and backorders to restore set.
	 * @param array       $snapshot Snapshot.
	 * @param string      $ref      Product id.
	 * @return void
	 */
	private function restoreDelta( \WC_Product $p, array $snapshot, string $ref ): void {
		$delta = (int) ( $snapshot['qty'] ?? 0 ) - (int) ( $snapshot['after_qty'] ?? 0 );
		$cur   = (int) $p->get_stock_quantity( 'edit' );
		$moved = false;
		if ( $delta > 0 ) {
			wc_update_product_stock( $p, $delta, 'increase' );
			$moved = true;
		} elseif ( $delta < 0 ) {
			$dec = min( -$delta, max( $cur, 0 ) );
			if ( $dec > 0 ) {
				wc_update_product_stock( $p, $dec, 'decrease' );
				$moved = true;
			}
			if ( $cur + $delta < 0 ) {
				Logger::log(
					Logger::WARNING,
					'rollback.clamped_zero',
					array(
						'object_type' => 'product',
						'object_id'   => $ref,
						'context'     => array(
							'current'  => $cur,
							'delta'    => $delta,
							'restored' => 0,
						),
					)
				);
			}
		}
		// wc_update_product_stock() saves the product whose stock it moved, with what is set on it, and WooCommerce
		// recomputes the stock status from the new quantity there. When it saved nothing of this product, one save does.
		if ( ! $moved || ! $p->managing_stock() || $p->get_stock_managed_by_id() !== $p->get_id() ) {
			$p->save();
		}
	}
}
