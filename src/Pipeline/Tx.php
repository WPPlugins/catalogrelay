<?php
/**
 * Transaction wrapper for creating a product atomically (design 6.2).
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Pipeline;

use Rotosix\CatalogRelay\Vendor\Core\Log\LogMaintenance;

/**
 * A product, its meta and its ledger registration commit together. When the process dies, MySQL rolls the open
 * transaction back, so no half-created product with a missing row key remains. Tables that are not InnoDB cannot be rolled
 * back; the importer then relies on reconcile() and fails undecidable rows instead of risking duplicates.
 */
final class Tx {

	/**
	 * Nesting depth.
	 *
	 * @var int
	 */
	private static $depth = 0;

	/**
	 * Whether the posts table supports transactions.
	 *
	 * @var bool|null
	 */
	private static $innodb = null;

	/**
	 * Whether abortOpen() is hooked to shutdown.
	 *
	 * @var bool
	 */
	private static $atShutdown = false;

	/**
	 * Whether transactions are available.
	 *
	 * @return bool
	 */
	public static function available(): bool {
		global $wpdb;
		if ( null === self::$innodb ) {
			$engine       = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $wpdb->posts ) );
			self::$innodb = 'innodb' === strtolower( $engine );
		}
		return self::$innodb;
	}

	/**
	 * Run a callable in a transaction.
	 *
	 * @param callable $fn Callable.
	 * @return mixed Its return value.
	 * @throws \Throwable Re-thrown after the rollback.
	 */
	public static function run( callable $fn ) {
		global $wpdb;
		if ( self::$depth > 0 || ! self::available() ) {
			return call_user_func( $fn );
		}
		if ( ! self::$atShutdown ) {
			self::$atShutdown = true;
			// Before every other shutdown callback (Action Scheduler's failure mark, BulkMode::leave()): a fatal error inside
			// the callback leaves the transaction open, and what they write would be discarded with it.
			add_action( 'shutdown', array( __CLASS__, 'abortOpen' ), PHP_INT_MIN );
		}
		++self::$depth;
		LogMaintenance::holdTrims(); // No log trim inside the transaction.
		$wpdb->query( 'START TRANSACTION' );
		try {
			$result = call_user_func( $fn );
			if ( false === $wpdb->query( 'COMMIT' ) ) {
				throw new \RuntimeException( 'The transaction could not be committed: ' . $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- never echoed raw.
			}
			self::$depth = max( 0, self::$depth - 1 );
			return $result;
		} catch ( \Throwable $e ) {
			if ( ! $e instanceof \Rotosix\CatalogRelay\Vendor\Core\Testing\SimulatedKill ) {
				$wpdb->query( 'ROLLBACK' );
			}
			self::$depth = max( 0, self::$depth - 1 );
			throw $e;
		} finally {
			LogMaintenance::releaseTrims();
		}
	}

	/**
	 * Inside the transaction: the post must still be there. A deadlock makes the server roll the whole transaction back
	 * (wpdb only returns false, which WooCommerce ignores for most of its statements) and the rest of the create then
	 * commits on its own, without the product.
	 *
	 * @param int $id Post id.
	 * @return void
	 * @throws \RuntimeException When the post is gone.
	 */
	public static function assertHas( int $id ): void {
		global $wpdb;
		if ( self::$depth > 0 && ! $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID = %d", $id ) ) ) {
			throw new \RuntimeException( 'The transaction was lost: post ' . $id . ' is gone.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- never echoed raw.
		}
	}

	/**
	 * Roll back a transaction that is still open at shutdown (a fatal error inside run() skips its COMMIT and ROLLBACK).
	 *
	 * @return void
	 */
	public static function abortOpen(): void {
		global $wpdb;
		if ( self::$depth < 1 ) {
			return;
		}
		self::$depth = 0;
		$wpdb->query( 'ROLLBACK' );
		LogMaintenance::releaseTrims();
	}

	/**
	 * Whether a transaction of run() is open.
	 *
	 * @return bool
	 */
	public static function open(): bool {
		return self::$depth > 0;
	}
}
