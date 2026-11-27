<?php
/**
 * Snapshot adapter: products created by an import (P09-FR-005 AC2, FR-012).
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Ledger;

use Rotosix\CatalogRelay\Vendor\Core\Exception\RestoreFailed;
use Rotosix\CatalogRelay\Vendor\Core\Ledger\SnapshotAdapterInterface;
use Rotosix\CatalogRelay\Vendor\Core\Plan\DryRunGuard;
use Rotosix\CatalogRelay\Vendor\Core\Plan\Fingerprint;

/**
 * Reference: product id. The object "did not exist" before the batch (snapshot empty), so restoring means making it
 * absent, which is a move to the trash (never a permanent delete; a site without a trash, EMPTY_TRASH_DAYS = 0, has
 * WordPress delete it instead, and the rollback preview says so). The fingerprint covers name (not of a variation: WooCommerce
 * generates it), SKU, prices, status, descriptions and whether an order refers to the product: a product that was edited or
 * ordered after the import is a conflict. For a variable product it also counts the variations that would go to the trash with it although they were
 * added or changed after the import. Images, stock and categories are left out because later import steps change them.
 */
final class CreatedAdapter implements SnapshotAdapterInterface {

	const ID = 'catalogrelay.created';

	/**
	 * Products whose snapshot is being taken: they exist but count as "not there yet" until the write callback ran.
	 *
	 * @var array<string,bool>
	 */
	private static $creating = array();

	/**
	 * Products whose registration just ended: the next fingerprint, guardedWrite()'s post-write state, does not ask the
	 * order tables (the id was inserted in the still open transaction, so no order line can refer to it yet).
	 *
	 * @var array<string,bool>
	 */
	private static $fresh = array();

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
	 * Mark a just-created product as "being registered".
	 *
	 * @param int $id Product id.
	 * @return void
	 */
	public static function markCreating( int $id ): void {
		self::$creating[ 'p' . $id ] = true;
		unset( self::$fresh[ 'p' . $id ] );
	}

	/**
	 * End the registration phase (call from the guardedWrite callback).
	 *
	 * @param int $id Product id.
	 * @return void
	 */
	public static function unmarkCreating( int $id ): void {
		unset( self::$creating[ 'p' . $id ] );
		self::$fresh[ 'p' . $id ] = true;
	}

	/**
	 * Snapshot: none, the product did not exist before the import.
	 *
	 * @param string $ref Product id.
	 * @return array|null
	 */
	public function capture( string $ref ): ?array {
		return null;
	}

	/**
	 * Fingerprint.
	 *
	 * @param string $ref Product id.
	 * @return string|null
	 */
	public function fingerprint( string $ref ): ?string {
		if ( isset( self::$creating[ 'p' . $ref ] ) ) {
			return null;
		}
		$fresh = isset( self::$fresh[ 'p' . $ref ] );
		unset( self::$fresh[ 'p' . $ref ] );
		$p = ProductSnapshot::load( $ref );
		if ( ! $p ) {
			return null;
		}
		$fields = array(
			'name'              => (string) $p->get_name( 'edit' ),
			'sku'               => (string) $p->get_sku( 'edit' ),
			'reg'               => ProductSnapshot::dec( $p->get_regular_price( 'edit' ) ),
			'sale'              => ProductSnapshot::dec( $p->get_sale_price( 'edit' ) ),
			'status'            => (string) $p->get_status( 'edit' ),
			'description'       => (string) $p->get_description( 'edit' ),
			'short_description' => (string) $p->get_short_description( 'edit' ),
			'has_orders'        => ! $fresh && OrderRefChecker::referenced( (int) $ref ),
		);
		if ( $p->is_type( 'variation' ) ) {
			// WooCommerce generates a variation's name from its parent's name and the attribute values (and renames it with
			// them): renaming the parent or a term is no change of the variation.
			unset( $fields['name'] );
			$fp = Fingerprint::of( $fields );
			if ( ! $fresh ) {
				// Fingerprints recorded before the name was left out still compare as they were recorded.
				$named = Fingerprint::of( array_merge( $fields, array( 'name' => (string) $p->get_name( 'edit' ) ) ) );
				if ( $named === $this->recorded( $ref ) ) {
					return $named;
				}
			}
			return $fp;
		}
		$kept = $fresh || ! $p->is_type( 'variable' ) ? 0 : $this->keptVariations( (int) $ref );
		if ( $kept > 0 ) {
			$fields['kept_variations'] = $kept; // Only then: the fingerprints recorded when products were created stay valid.
		}
		return Fingerprint::of( $fields );
	}

	/**
	 * Post-write fingerprint recorded for a product (its latest registration).
	 *
	 * @param string $ref Product id.
	 * @return string|null
	 */
	private function recorded( string $ref ): ?string {
		global $wpdb;
		$fp = $wpdb->get_var( $wpdb->prepare( 'SELECT post_fp FROM %i WHERE adapter = %s AND object_ref = %s ORDER BY id DESC LIMIT 1', $wpdb->prefix . 'catalogrelay_ledger', self::ID, $ref ) );
		return null === $fp ? null : (string) $fp;
	}

	/**
	 * Variations of a created variable product that the trash must not take with it: WooCommerce trashes every variation
	 * together with its parent, also one added after the import (by hand or by another import) or one changed since (its
	 * own fingerprint is no longer the one recorded after the import, so its row is a conflict that is kept).
	 *
	 * @param int $parent Product id.
	 * @return int
	 */
	private function keptVariations( int $parent ): int {
		global $wpdb;
		$kids  = array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM %i WHERE post_parent = %d AND post_type = 'product_variation' AND post_status NOT IN ('trash', 'auto-draft')", $wpdb->posts, $parent ) ) );
		$table = $wpdb->prefix . 'catalogrelay_ledger';
		$batch = $kids ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT batch_id FROM %i WHERE adapter = %s AND object_ref = %s ORDER BY id DESC LIMIT 1', $table, self::ID, (string) $parent ) ) : 0;
		if ( $batch < 1 ) {
			return 0;
		}
		$in   = implode( ', ', array_fill( 0, count( $kids ), '%s' ) );
		$post = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT object_ref, post_fp FROM %i WHERE batch_id = %d AND adapter = %s AND object_ref IN ($in)", array_merge( array( $table, $batch, self::ID ), $kids ) ), ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders generated from a list.
			$post[ (string) $r['object_ref'] ] = $r['post_fp'];
		}
		$n = 0;
		foreach ( $kids as $kid ) {
			if ( ! isset( $post[ $kid ] ) || $this->fingerprint( $kid ) !== (string) $post[ $kid ] ) {
				++$n;
			}
		}
		return $n;
	}

	/**
	 * Move the product to the trash.
	 *
	 * @param string $ref      Product id.
	 * @param array  $snapshot Empty.
	 * @return void
	 * @throws RestoreFailed When the product cannot be trashed.
	 */
	public function restore( string $ref, array $snapshot ): void {
		DryRunGuard::assertWritable( 'CreatedAdapter::restore' );
		unset( $snapshot );
		$p = ProductSnapshot::load( $ref );
		if ( ! $p ) {
			return;
		}
		$parent = $p->is_type( 'variation' ) ? $p->get_parent_id() : 0;
		if ( false === $p->delete( false ) ) {
			throw new RestoreFailed( 'Product ' . $ref . ' could not be moved to the trash.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the message is returned as JSON or escaped on render, never echoed raw.
		}
		if ( $parent > 0 ) {
			\Rotosix\CatalogRelay\Pipeline\ParentSync::syncNow( $parent );
		}
	}
}
