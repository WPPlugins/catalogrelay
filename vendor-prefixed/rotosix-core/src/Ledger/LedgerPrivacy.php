<?php
/**
 * Personal data in snapshots (AC-005-12).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Ledger;

use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;
use Rotosix\CatalogRelay\Vendor\Core\Loader\Schema;
use Rotosix\CatalogRelay\Vendor\Core\Log\Redactor;

/**
 * Rows written with an "email" subject can be exported and erased on request: the snapshot is deleted and the row becomes
 * "purged".
 */
final class LedgerPrivacy {

	const PER_PAGE = 100;

	/**
	 * Fingerprint of an erased snapshot: never equal to a hash, and not "" (= the object did not exist).
	 */
	const ERASED_FP = 'erased';

	/**
	 * Erase the snapshots of a subject.
	 *
	 * @param ProductDescriptor $d        Product.
	 * @param string            $email    Email address.
	 * @param int               $retained Set to the rows kept: quarantined objects whose adapter could not purge them.
	 * @return int Rows erased.
	 */
	public static function erase( ProductDescriptor $d, string $email, int &$retained = 0 ): int {
		global $wpdb;
		$table = Schema::table( $d, 'ledger' );
		$hash  = Redactor::subjectHash( $email );
		// A quarantined object is purged by its adapter first: relabelling its row alone would keep the parked copy for good.
		$svc = new LedgerService( $d );
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE subject_hash = %s AND state = 'quarantined'", $table, $hash ) ) as $id ) {
			try {
				$svc->purgeRow( (int) $id ); // Releases its bytes and marks it "purged".
			} catch ( \Throwable $e ) {
				unset( $e ); // Kept quarantined with its snapshot (the adapter needs it); reported as retained.
			}
		}
		$parked = "'quarantined', 'quarantining', 'releasing'"; // Rows whose object may still be parked: never relabelled.
		$ids    = $wpdb->get_results( $wpdb->prepare( "SELECT id, batch_id, snap_bytes FROM %i WHERE subject_hash = %s AND state NOT IN ({$parked})", $table, $hash ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed list.
		foreach ( (array) $ids as $row ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET snapshot_bytes = GREATEST(snapshot_bytes, %d) - %d WHERE id = %d', Schema::table( $d, 'ledger_batches' ), (int) $row['snap_bytes'], (int) $row['snap_bytes'], (int) $row['batch_id'] ) );
		}
		// The fingerprints go too: they are plain hashes of the erased values.
		$n        = $wpdb->query( $wpdb->prepare( "UPDATE %i SET snapshot = NULL, snap_enc = 0, snap_bytes = 0, snapshot_fp = %s, post_fp = NULL, state = 'purged', subject_hash = NULL, updated_at = %s WHERE subject_hash = %s AND state NOT IN ({$parked})", $table, self::ERASED_FP, gmdate( 'Y-m-d H:i:s' ), $hash ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed list.
		$retained = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE subject_hash = %s', $table, $hash ) );
		return is_int( $n ) ? $n : 0;
	}

	/**
	 * Export the snapshots of a subject (WordPress personal data exporter).
	 *
	 * @param ProductDescriptor $d     Product.
	 * @param string            $email Email address.
	 * @param int               $page  1-based page.
	 * @return array {data:array[], done:bool}
	 */
	public static function export( ProductDescriptor $d, string $email, int $page ): array {
		global $wpdb;
		$page = max( 1, $page );
		// Newest first: an expiring batch (usually the oldest) deletes its rows between two pages, which with oldest-first
		// paging shifted rows still to come below the next offset.
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT id, batch_id, adapter, object_ref, snapshot, snap_enc, updated_at FROM %i WHERE subject_hash = %s ORDER BY id DESC LIMIT %d OFFSET %d', Schema::table( $d, 'ledger' ), Redactor::subjectHash( $email ), self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE ),
			ARRAY_A
		);
		$rows = is_array( $rows ) ? $rows : array();
		$data = array();
		foreach ( $rows as $row ) {
			$snap   = SnapshotCodec::decode( null === $row['snapshot'] ? null : (string) $row['snapshot'], (int) $row['snap_enc'] );
			$data[] = array(
				'group_id'    => $d->prefix . 'ledger',
				'group_label' => __( 'Rollback snapshots', 'catalogrelay' ),
				'item_id'     => $d->prefix . 'ledger-' . $row['id'],
				'data'        => array(
					array(
						'name'  => __( 'Time (UTC)', 'catalogrelay' ),
						'value' => $row['updated_at'],
					),
					array(
						'name'  => __( 'Object', 'catalogrelay' ),
						'value' => $row['adapter'] . ' ' . $row['object_ref'],
					),
					array(
						'name'  => __( 'Saved state', 'catalogrelay' ),
						'value' => null === $snap ? '' : (string) wp_json_encode( $snap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR ),
					),
				),
			);
		}
		return array(
			'data' => $data,
			'done' => count( $rows ) < self::PER_PAGE,
		);
	}
}
