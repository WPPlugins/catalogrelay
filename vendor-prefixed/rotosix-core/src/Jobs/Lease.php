<?php
/**
 * Database lease lock (design 6.1).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Jobs;

use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;
use Rotosix\CatalogRelay\Vendor\Core\Loader\Schema;

/**
 * A job row is locked by lock_owner until lock_expires (Unix seconds of the database clock). lease_seq changes on every
 * renewal so the UPDATE always modifies the row (mysqli reports 0 affected rows for identical values).
 */
final class Lease {

	const TTL = 120;

	/**
	 * Try to take the lease.
	 *
	 * @param ProductDescriptor $d     Product.
	 * @param int               $jobId Job.
	 * @param string            $owner New unique owner token.
	 * @return string '' when not acquired, "acquired", or "takeover" (an expired lease of a dead worker was taken over).
	 */
	public static function acquire( ProductDescriptor $d, int $jobId, string $owner ): string {
		global $wpdb;
		$table  = Schema::table( $d, 'jobs' );
		$before = $wpdb->get_row( $wpdb->prepare( 'SELECT lock_owner, (lock_expires < UNIX_TIMESTAMP()) AS expired FROM %i WHERE id = %d', $table, $jobId ), ARRAY_A );
		if ( ! $before ) {
			return '';
		}
		$n = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET lock_owner = %s, lock_expires = UNIX_TIMESTAMP() + %d, lease_seq = lease_seq + 1, heartbeat_at = UNIX_TIMESTAMP() WHERE id = %d AND (lock_expires < UNIX_TIMESTAMP() OR lock_owner = %s)',
				$table,
				$owner,
				self::TTL,
				$jobId,
				$owner
			)
		);
		if ( 1 !== $n ) {
			return '';
		}
		$had_owner = isset( $before['lock_owner'] ) && '' !== (string) $before['lock_owner'];
		return ( $had_owner && '1' === (string) $before['expired'] ) ? 'takeover' : 'acquired';
	}

	/**
	 * Extend the lease and refresh the heartbeat.
	 *
	 * @param ProductDescriptor $d     Product.
	 * @param int               $jobId Job.
	 * @param string            $owner Owner token.
	 * @return bool False when the lease was lost.
	 */
	public static function renew( ProductDescriptor $d, int $jobId, string $owner ): bool {
		global $wpdb;
		$n = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET lock_expires = UNIX_TIMESTAMP() + %d, lease_seq = lease_seq + 1, heartbeat_at = UNIX_TIMESTAMP() WHERE id = %d AND lock_owner = %s',
				Schema::table( $d, 'jobs' ),
				self::TTL,
				$jobId,
				$owner
			)
		);
		return 1 === $n;
	}

	/**
	 * Give the lease back.
	 *
	 * @param ProductDescriptor $d     Product.
	 * @param int               $jobId Job.
	 * @param string            $owner Owner token.
	 * @return void
	 */
	public static function release( ProductDescriptor $d, int $jobId, string $owner ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET lock_owner = NULL, lock_expires = 0 WHERE id = %d AND lock_owner = %s', Schema::table( $d, 'jobs' ), $jobId, $owner ) );
	}
}
