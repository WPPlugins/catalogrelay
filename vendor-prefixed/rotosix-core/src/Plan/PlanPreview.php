<?php
/**
 * Plan preview (summary, paging, CSV, verification).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Plan;

use Rotosix\CatalogRelay\Vendor\Core\Loader\Container;
use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;
use Rotosix\CatalogRelay\Vendor\Core\Loader\Schema;
use Rotosix\CatalogRelay\Vendor\Core\Log\CsvExporter;

/**
 * Read-only views of a plan. Large plans are never loaded as a whole: the summary is precomputed, details are keyset-paged
 * and the CSV export streams (AC-004-4).
 */
final class PlanPreview {

	const PAGE = 100;

	/**
	 * Summary and status of a plan.
	 *
	 * @param int $id Plan id.
	 * @return array|null
	 */
	public static function summary( int $id ): ?array {
		return self::summaryFor( Container::requireCurrent(), $id );
	}

	/**
	 * summary() for an explicit product.
	 *
	 * @param ProductDescriptor $d  Product.
	 * @param int               $id Plan.
	 * @return array|null
	 */
	public static function summaryFor( ProductDescriptor $d, int $id ): ?array {
		$plan = PlanStore::find( $d, $id );
		if ( ! $plan ) {
			return null;
		}
		$summary = json_decode( (string) $plan['summary_json'], true );
		$meta    = json_decode( (string) $plan['meta_json'], true );
		$op_n    = (int) $plan['op_count'];
		$expired = null !== $plan['expires_at'] && strtotime( $plan['expires_at'] . ' UTC' ) <= time();
		$ready   = PlanStore::READY === $plan['status'] && ! $expired;
		return array(
			'id'           => (int) $plan['id'],
			'type'         => $plan['plan_type'],
			'mode'         => $plan['mode'],
			'status'       => $plan['status'],
			'op_count'     => $op_n,
			'content_hash' => $plan['content_hash'],
			'expires_at'   => $plan['expires_at'],
			'expired'      => $expired,
			'summary'      => is_array( $summary ) ? $summary : array(),
			'meta'         => is_array( $meta ) ? $meta : array(),
			'confirmable'  => $ready && 'executable' === $plan['mode'] && $op_n > 0,
			'empty'        => PlanStore::READY === $plan['status'] && 'executable' === $plan['mode'] && 0 === $op_n,
			'exec_job_id'  => null === $plan['exec_job_id'] ? null : (int) $plan['exec_job_id'],
		);
	}

	/**
	 * One page of operations in sequence order.
	 *
	 * @param int  $id       Plan.
	 * @param int  $afterSeq Return operations with a higher seq.
	 * @param int  $limit    Page size (1-500, default 100).
	 * @param bool $notDone  Only operations whose exec_status is not "done" (what a run did not apply).
	 * @return array {ops:array[], next_after_seq:int|null}
	 */
	public static function page( int $id, int $afterSeq, int $limit = self::PAGE, bool $notDone = false ): array {
		return self::pageFor( Container::requireCurrent(), $id, $afterSeq, $limit, $notDone );
	}

	/**
	 * page() for an explicit product.
	 *
	 * @param ProductDescriptor $d        Product.
	 * @param int               $id       Plan.
	 * @param int               $afterSeq After seq.
	 * @param int               $limit    Limit.
	 * @param bool              $notDone  Only operations that are not done.
	 * @return array
	 */
	public static function pageFor( ProductDescriptor $d, int $id, int $afterSeq, int $limit = self::PAGE, bool $notDone = false ): array {
		global $wpdb;
		$limit = max( 1, min( 500, $limit ) );
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT seq, op_key, op_type, adapter, object_ref, changes_json, risk_level, risk_tags, exec_status, exec_msg FROM %i WHERE plan_id = %d AND seq > %d AND ( %d = 0 OR exec_status <> 'done' ) ORDER BY seq LIMIT %d", Schema::table( $d, 'plan_ops' ), $id, $afterSeq, $notDone ? 1 : 0, $limit + 1 ), ARRAY_A );
		$more  = count( $rows ) > $limit;
		$rows  = array_slice( $rows, 0, $limit );
		$ops   = array();
		foreach ( $rows as $row ) {
			$ops[] = array(
				'seq'         => (int) $row['seq'],
				'op_key'      => $row['op_key'],
				'op_type'     => $row['op_type'],
				'adapter'     => $row['adapter'],
				'object_ref'  => $row['object_ref'],
				'changes'     => json_decode( (string) $row['changes_json'], true ),
				'risk_level'  => (int) $row['risk_level'],
				'risk_tags'   => '' === $row['risk_tags'] ? array() : explode( ',', (string) $row['risk_tags'] ),
				'exec_status' => $row['exec_status'],
				'exec_msg'    => $row['exec_msg'],
			);
		}
		$last = $ops ? $ops[ count( $ops ) - 1 ]['seq'] : null;
		return array(
			'ops'            => $ops,
			'next_after_seq' => $more ? $last : null,
		);
	}

	/**
	 * Stream the full detail as CSV (one row per field change). Without a stream the CSV is sent as a download.
	 *
	 * @param int           $id     Plan.
	 * @param resource|null $stream Writable stream.
	 * @return int Rows written (excluding the header).
	 */
	public static function exportCsv( int $id, $stream = null ): int {
		return self::exportCsvFor( Container::requireCurrent(), $id, $stream );
	}

	/**
	 * exportCsv() for an explicit product.
	 *
	 * @param ProductDescriptor $d      Product.
	 * @param int               $id     Plan.
	 * @param resource|null     $stream Stream.
	 * @return int
	 */
	public static function exportCsvFor( ProductDescriptor $d, int $id, $stream = null ): int {
		$download = null === $stream;
		if ( $download ) {
			nocache_headers();
			header( 'Content-Type: text/csv; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $d->id . '-plan-' . $id . '.csv' ) . '"' );
			$stream = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming export.
		}
		fwrite( $stream, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- streaming export.
		fputcsv( $stream, array( 'seq', 'op_type', 'adapter', 'object_ref', 'field', 'before', 'after', 'risk_level', 'risk_tags', 'exec_status', 'exec_msg' ), ',', '"', '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fputcsv
		$after = 0;
		$count = 0;
		do {
			$page = self::pageFor( $d, $id, $after, 500 );
			foreach ( $page['ops'] as $op ) {
				$changes = $op['changes'] ? $op['changes'] : array( array() );
				foreach ( $changes as $change ) {
					$cells = array(
						$op['seq'],
						$op['op_type'],
						$op['adapter'],
						$op['object_ref'],
						$change['field'] ?? '',
						self::flat( $change['before'] ?? '' ),
						self::flat( $change['after'] ?? '' ),
						$op['risk_level'],
						implode( ',', $op['risk_tags'] ),
						$op['exec_status'],
						(string) $op['exec_msg'],
					);
					fputcsv( $stream, array_map( array( __CLASS__, 'cell' ), $cells ), ',', '"', '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fputcsv
					++$count;
				}
				$after = $op['seq'];
			}
		} while ( null !== $page['next_after_seq'] );
		if ( $download ) {
			fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		return $count;
	}

	/**
	 * CSV cell with formula-injection protection.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public static function cell( $value ): string {
		return CsvExporter::escape( (string) $value );
	}

	/**
	 * Flatten a before/after value into text.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function flat( $value ): string {
		return is_scalar( $value ) || null === $value ? (string) $value : (string) wp_json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	/**
	 * Whether a hash matches a plan that is ready and not expired (works for header-only previews too).
	 *
	 * @param int    $id       Plan.
	 * @param string $hashSeen Hash.
	 * @return bool
	 */
	public static function verify( int $id, string $hashSeen ): bool {
		return self::verifyFor( Container::requireCurrent(), $id, $hashSeen );
	}

	/**
	 * verify() for an explicit product.
	 *
	 * @param ProductDescriptor $d        Product.
	 * @param int               $id       Plan.
	 * @param string            $hashSeen Hash.
	 * @return bool
	 */
	public static function verifyFor( ProductDescriptor $d, int $id, string $hashSeen ): bool {
		$plan = PlanStore::find( $d, $id );
		if ( ! $plan || PlanStore::READY !== $plan['status'] || null === $plan['content_hash'] || '' === $hashSeen ) {
			return false;
		}
		if ( strtotime( (string) $plan['expires_at'] . ' UTC' ) <= time() ) {
			return false;
		}
		return hash_equals( (string) $plan['content_hash'], strtolower( $hashSeen ) );
	}
}
