<?php
/**
 * plans / plan_ops persistence helpers.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Plan;

use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;
use Rotosix\CatalogRelay\Vendor\Core\Loader\Schema;
use Rotosix\CatalogRelay\Vendor\Core\Log\Logger;

/**
 * Shared SQL for the plan classes.
 */
final class PlanStore {

	const BUILDING  = 'building';
	const READY     = 'ready';
	const EXECUTING = 'executing';
	const EXECUTED  = 'executed';
	const EXPIRED   = 'expired';
	const FAILED    = 'failed';
	const DISCARDED = 'discarded';

	/**
	 * Load a plan row.
	 *
	 * @param ProductDescriptor $d  Product.
	 * @param int               $id Plan id.
	 * @return array|null
	 */
	public static function find( ProductDescriptor $d, int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Schema::table( $d, 'plans' ), $id ), ARRAY_A );
		return $row ? $row : null;
	}

	/**
	 * Conditional status change.
	 *
	 * @param ProductDescriptor $d      Product.
	 * @param int               $id     Plan.
	 * @param string[]          $from   Allowed current statuses.
	 * @param string            $to     New status.
	 * @param array             $values Extra columns.
	 * @return bool
	 */
	public static function transition( ProductDescriptor $d, int $id, array $from, string $to, array $values = array() ): bool {
		global $wpdb;
		$row = self::find( $d, $id );
		if ( ! $row || ! in_array( $row['status'], $from, true ) ) {
			return false;
		}
		$values['status'] = $to;
		$n                = $wpdb->update(
			Schema::table( $d, 'plans' ),
			$values,
			array(
				'id'     => $id,
				'status' => $row['status'],
			)
		); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
		if ( 1 !== $n ) {
			return false;
		}
		self::announce( $d, $id, $to, (string) $row['plan_type'], (string) $row['status'] );
		return true;
	}

	/**
	 * Hook and log for a status change.
	 *
	 * @param ProductDescriptor $d    Product.
	 * @param int               $id   Plan.
	 * @param string            $to   New status.
	 * @param string            $type Plan type.
	 * @param string            $prev Previous status.
	 * @return void
	 */
	public static function announce( ProductDescriptor $d, int $id, string $to, string $type, string $prev ): void {
		Logger::log(
			self::FAILED === $to ? Logger::ERROR : Logger::INFO,
			'plan.' . $to,
			array(
				'object_type' => 'plan',
				'object_id'   => (string) $id,
				'context'     => array(
					'type' => $type,
					'prev' => $prev,
				),
			)
		); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
		do_action( $d->prefix . 'core_plan_status_changed', $id, $to, $type, $prev );
	}

	/**
	 * Hash chain value over the stored operations (streamed in batches), recomputing each op hash from its columns.
	 *
	 * @param ProductDescriptor $d       Product.
	 * @param int               $planId  Plan.
	 * @param int               $after   Start after this seq.
	 * @param string            $chain   Chain value at that point.
	 * @param int               $limit   Batch size.
	 * @return array {chain:string, last:int, count:int, tampered:bool}
	 */
	public static function foldChain( ProductDescriptor $d, int $planId, int $after, string $chain, int $limit ): array {
		global $wpdb;
		$rows     = $wpdb->get_results( $wpdb->prepare( 'SELECT seq, op_type, adapter, object_ref, changes_json, risk_tags, pre_fp, op_hash FROM %i WHERE plan_id = %d AND seq > %d ORDER BY seq LIMIT %d', Schema::table( $d, 'plan_ops' ), $planId, $after, $limit ), ARRAY_A );
		$tampered = false;
		$last     = $after;
		foreach ( (array) $rows as $row ) {
			$changes = json_decode( (string) $row['changes_json'], true );
			$hash    = Fingerprint::opHash( (string) $row['op_type'], (string) $row['adapter'], (string) $row['object_ref'], is_array( $changes ) ? $changes : array(), (string) $row['pre_fp'], (string) $row['risk_tags'] );
			if ( $hash !== $row['op_hash'] ) {
				$tampered = true;
			}
			$chain = Fingerprint::chain( $chain, (string) $row['op_hash'] );
			$last  = (int) $row['seq'];
		}
		return array(
			'chain'    => $chain,
			'last'     => $last,
			'count'    => count( (array) $rows ),
			'tampered' => $tampered,
		);
	}
}
