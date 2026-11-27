<?php
/**
 * Row identity for idempotent creation (P09-FR-003, design 6.2).
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Pipeline;

/**
 * sha1(sha256 of the normalized file : row number : random key of the root job). It is stored in the product meta
 * _catalogrelay_row_key in the same transaction as the product, so a resumed import (and its retries) finds out which rows
 * it already created, and never takes a product another import of the same file created as its own. Jobs created before
 * the root key existed use sha1(sha256 : row number).
 */
final class RowKey {

	const META = '_catalogrelay_row_key';

	/**
	 * Key of a row.
	 *
	 * @param string $sha256Norm Sha256 of the normalized file.
	 * @param int    $row        Row number.
	 * @param string $root       Random key of the root job ('' for a job created before it existed).
	 * @return string
	 */
	public static function of( string $sha256Norm, int $row, string $root = '' ): string {
		return sha1( $sha256Norm . ':' . $row . ( '' === $root ? '' : ':' . $root ) );
	}

	/**
	 * Product created for a key since a point in time (the time window keeps a second, independent import of the same file
	 * from mistaking the first import's products for its own).
	 *
	 * @param string $key   Row key.
	 * @param string $since UTC datetime of the root job.
	 * @return int Product id or 0.
	 */
	public static function find( string $key, string $since ): int {
		global $wpdb;
		$floor = gmdate( 'Y-m-d H:i:s', max( 0, (int) strtotime( $since . ' UTC' ) - 60 ) );
		$id    = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT m.post_id FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = %s AND m.meta_value = %s AND p.post_date_gmt >= %s AND p.post_status <> 'trash' ORDER BY m.post_id LIMIT 1",
				self::META,
				$key,
				$floor
			)
		);
		return (int) $id;
	}
}
