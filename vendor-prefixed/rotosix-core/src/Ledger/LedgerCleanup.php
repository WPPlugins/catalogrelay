<?php
/**
 * Ledger retention (design 6.6).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Ledger;

use Rotosix\CatalogRelay\Vendor\Core\Exception\BatchBusy;
use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;
use Rotosix\CatalogRelay\Vendor\Core\Loader\Schema;
use Rotosix\CatalogRelay\Vendor\Core\Log\Logger;

/**
 * Daily WP-Cron task: finish rollbacks whose job ended without setting the batch status, purge expired quarantine items,
 * expire batches past their retention (batches with expires_at = NULL are never selected), and finish deleting rows of
 * batches that were expired but not fully emptied. A pass cut short by its time budget continues a minute later through a
 * single follow-up event (its own hook: the daily event is always scheduled).
 */
final class LedgerCleanup {

	const BUDGET_S = 8.0;

	/**
	 * Cron hook.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return string
	 */
	public static function hook( ProductDescriptor $d ): string {
		return $d->prefix . 'core_ledger_cleanup';
	}

	/**
	 * Cron hook of the single follow-up event that continues a pass cut short by its time budget.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return string
	 */
	public static function continueHook( ProductDescriptor $d ): string {
		return $d->prefix . 'core_ledger_cleanup_continue';
	}

	/**
	 * Run the cleanup.
	 *
	 * @param ProductDescriptor $d    Product.
	 * @param array             $opts budget_s.
	 * @return array {purged:int, expired:int, resumed:int}
	 */
	public static function run( ProductDescriptor $d, array $opts = array() ): array {
		global $wpdb;
		$svc     = new LedgerService( $d );
		$ledger  = Schema::table( $d, 'ledger' );
		$batches = Schema::table( $d, 'ledger_batches' );
		$budget  = isset( $opts['budget_s'] ) ? (float) $opts['budget_s'] : self::BUDGET_S;
		$start   = microtime( true );
		$out     = array(
			'purged'  => 0,
			'expired' => 0,
			'resumed' => 0,
		);
		$svc->finishStuckRollbacks(); // Before the expiry: such a batch expires on time again.
		$due = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE state = 'quarantined' AND quarantine_until < UTC_TIMESTAMP() ORDER BY id LIMIT 500", $ledger ) );
		foreach ( (array) $due as $row_id ) {
			try {
				if ( $svc->purgeRow( (int) $row_id ) ) {
					++$out['purged'];
				}
			} catch ( \Throwable $e ) {
				Logger::log(
					Logger::ERROR,
					'ledger.purge_failed',
					array(
						'object_type' => 'ledger_row',
						'object_id'   => (string) $row_id,
						'context'     => array( 'error' => $e->getMessage() ),
					)
				); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
			}
		}
		$stale = (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE status NOT IN ('expired', 'rolling_back') AND expires_at IS NOT NULL AND expires_at < UTC_TIMESTAMP() ORDER BY id LIMIT 100", $batches ) );
		$more  = count( $stale ) >= 100;
		foreach ( $stale as $id ) {
			$rest = $budget - ( microtime( true ) - $start );
			if ( $rest <= 0 ) {
				$more = true;
				break;
			}
			try {
				// Its rows get what is left of the budget; the rest is deleted below or by the follow-up event.
				if ( $svc->expireBatch( (int) $id, max( 0.5, $rest ) ) ) {
					++$out['expired'];
				}
			} catch ( BatchBusy $e ) {
				unset( $e ); // A rollback started in the meantime: try again tomorrow.
			} catch ( \Throwable $e ) {
				Logger::log(
					Logger::ERROR,
					'ledger.expire_failed',
					array(
						'object_type' => 'ledger_batch',
						'object_id'   => (string) $id,
						'context'     => array( 'error' => $e->getMessage() ),
					)
				); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
			}
		}
		// An expired batch holds no snapshot bytes (design 5.5, Q2): drop bytes that writes after its expiry still added.
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET snapshot_bytes = 0 WHERE status = 'expired' AND snapshot_bytes <> 0", $batches ) );
		// Rows that may point at a parked object stay (deleteRows() keeps them): they would be picked again on every pass.
		$left = (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT l.batch_id FROM %i l JOIN %i b ON b.id = l.batch_id WHERE b.status = 'expired' AND l.state NOT IN (%s, %s, %s) LIMIT 20", $ledger, $batches, LedgerService::PARKED_STATES[0], LedgerService::PARKED_STATES[1], LedgerService::PARKED_STATES[2] ) );
		$more = $more || count( $left ) >= 20;
		foreach ( $left as $id ) {
			if ( microtime( true ) - $start >= $budget ) {
				$more = true;
				break;
			}
			if ( $svc->deleteRows( (int) $id, max( 0.5, $budget - ( microtime( true ) - $start ) ) ) ) {
				++$out['resumed'];
			} else {
				$more = true;
			}
		}
		if ( $more && ! wp_next_scheduled( self::continueHook( $d ) ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::continueHook( $d ) );
		}
		return $out;
	}
}
