<?php
/**
 * Log queries.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Log;

use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;
use Rotosix\CatalogRelay\Vendor\Core\Loader\Schema;

/**
 * Keyset-paginated reads (no OFFSET, no exact counts).
 */
final class LogRepository {

	const DEFAULT_LIMIT = 50;
	const MAX_LIMIT     = 500;

	/**
	 * Newest-first search. Filters: object_type, object_id, level (minimum), action, since, until (UTC datetimes),
	 * before_id (keyset cursor), limit (default 50).
	 *
	 * @param ProductDescriptor $d Product.
	 * @param array             $q Query.
	 * @return array {rows: array[], next_before_id: int|null}
	 */
	public static function search( ProductDescriptor $d, array $q = array() ): array {
		global $wpdb;
		$limit = self::limit( $q );
		$table = Schema::table( $d, $d->logPolicy()->table );
		$where = self::where( $q );
		if ( ! empty( $q['before_id'] ) ) {
			$where[] = $wpdb->prepare( 'id < %d', (int) $q['before_id'] );
		}
		$sql  = $wpdb->prepare( 'SELECT * FROM %i', $table ) . self::clause( $where ) . $wpdb->prepare( ' ORDER BY id DESC LIMIT %d', $limit + 1 );
		$rows = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- every fragment is prepared above.
		$rows = is_array( $rows ) ? $rows : array();
		$next = null;
		if ( count( $rows ) > $limit ) {
			array_pop( $rows );
			$next = (int) $rows[ count( $rows ) - 1 ]['id'];
		}
		return array(
			'rows'           => $rows,
			'next_before_id' => $next,
		);
	}

	/**
	 * Oldest-first batch for streaming export.
	 *
	 * @param ProductDescriptor $d        Product.
	 * @param array             $q        Filters as in search().
	 * @param int               $after_id Keyset cursor.
	 * @param int               $limit    Batch size.
	 * @return array[]
	 */
	public static function batchAfter( ProductDescriptor $d, array $q, int $after_id, int $limit ): array {
		global $wpdb;
		$table   = Schema::table( $d, $d->logPolicy()->table );
		$where   = self::where( $q );
		$where[] = $wpdb->prepare( 'id > %d', $after_id );
		$sql     = $wpdb->prepare( 'SELECT * FROM %i', $table ) . self::clause( $where ) . $wpdb->prepare( ' ORDER BY id ASC LIMIT %d', $limit );
		$rows    = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- every fragment is prepared above.
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Prepared filter fragments.
	 *
	 * @param array $q Query.
	 * @return string[]
	 */
	private static function where( array $q ): array {
		global $wpdb;
		$where = array();
		if ( isset( $q['object_type'] ) && '' !== $q['object_type'] ) {
			$where[] = $wpdb->prepare( 'object_type = %s', (string) $q['object_type'] );
		}
		if ( isset( $q['object_id'] ) && '' !== $q['object_id'] ) {
			$where[] = $wpdb->prepare( 'object_id = %s', (string) $q['object_id'] );
		}
		if ( ! empty( $q['level'] ) ) {
			$where[] = $wpdb->prepare( 'level >= %d', (int) $q['level'] );
		}
		if ( ! empty( $q['action'] ) ) {
			$where[] = $wpdb->prepare( 'action = %s', (string) $q['action'] );
		}
		if ( ! empty( $q['since'] ) ) {
			$where[] = $wpdb->prepare( 'ts_utc >= %s', (string) $q['since'] );
		}
		if ( ! empty( $q['until'] ) ) {
			$where[] = $wpdb->prepare( 'ts_utc <= %s', (string) $q['until'] );
		}
		return $where;
	}

	/**
	 * WHERE clause from fragments.
	 *
	 * @param string[] $where Fragments.
	 * @return string
	 */
	private static function clause( array $where ): string {
		return $where ? ' WHERE ' . implode( ' AND ', $where ) : '';
	}

	/**
	 * Page size.
	 *
	 * @param array $q Query.
	 * @return int
	 */
	private static function limit( array $q ): int {
		$limit = isset( $q['limit'] ) ? (int) $q['limit'] : self::DEFAULT_LIMIT;
		return max( 1, min( self::MAX_LIMIT, $limit ) );
	}
}
