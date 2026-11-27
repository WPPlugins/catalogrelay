<?php
/**
 * Webhook retry queue (AC-006-4).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Notify;

use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;
use Rotosix\CatalogRelay\Vendor\Core\Loader\SharedHooks;
use Rotosix\CatalogRelay\Vendor\Core\Log\Logger;
use Rotosix\CatalogRelay\Vendor\Core\Settings\SettingsStore;

/**
 * Up to 20 failed deliveries kept in the option {prefix}webhook_queue and retried after 1, 5 and 15 minutes by the single
 * cron event {prefix}core_webhook_retry; after the third retry the delivery is given up and logged.
 * The event is moved earlier when a new entry is due first, and recreated by heal() (admin and cron requests) when it got
 * lost while entries wait. A retry run claims each entry before it sends it (its next attempt is stored first), and every
 * write re-reads the queue, so an entry added meanwhile is kept and a run that dies or overlaps another does not send
 * the same entry again at once. An entry whose target came from the webhook URL setting is dropped when that setting
 * changed or was cleared.
 */
final class WebhookQueue {

	const MAX    = 20;
	const DELAYS = array( 60, 300, 900 );

	/**
	 * Option name.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return string
	 */
	public static function option( ProductDescriptor $d ): string {
		return $d->prefix . 'webhook_queue';
	}

	/**
	 * Cron hook.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return string
	 */
	public static function hook( ProductDescriptor $d ): string {
		return $d->prefix . 'core_webhook_retry';
	}

	/**
	 * Queued deliveries.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return array[]
	 */
	public static function all( ProductDescriptor $d ): array {
		$q = get_option( self::option( $d ), array() );
		return is_array( $q ) ? array_values( $q ) : array();
	}

	/**
	 * Queued deliveries as stored now (another request may have written since this one read the option).
	 *
	 * @param ProductDescriptor $d Product.
	 * @return array[]
	 */
	private static function fresh( ProductDescriptor $d ): array {
		$name = self::option( $d );
		wp_cache_delete( $name, 'options' );
		$not = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $not ) && isset( $not[ $name ] ) ) {
			unset( $not[ $name ] );
			wp_cache_set( 'notoptions', $not, 'options' );
		}
		return self::all( $d );
	}

	/**
	 * Queue a failed delivery for its first retry.
	 *
	 * @param ProductDescriptor $d     Product.
	 * @param array             $entry event, object_id, alert_key, exempt, url, explicit, time.
	 * @return bool False when the queue is full.
	 */
	public static function add( ProductDescriptor $d, array $entry ): bool {
		$queue = self::fresh( $d );
		if ( count( $queue ) >= self::MAX ) {
			Logger::log(
				Logger::WARNING,
				'alert.webhook_queue_full',
				array(
					'object_type' => 'alert',
					'object_id'   => (string) ( $entry['alert_key'] ?? '' ),
				)
			); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
			self::schedule( $d, $queue );
			return false;
		}
		$entry['id']      = wp_generate_uuid4();
		$entry['retries'] = 0;
		$entry['next_at'] = time() + self::DELAYS[0];
		$queue[]          = $entry;
		update_option( self::option( $d ), $queue, false );
		self::schedule( $d, $queue );
		return true;
	}

	/**
	 * Schedule the single retry event for the earliest due entry (an event set for later is moved earlier).
	 *
	 * @param ProductDescriptor $d     Product.
	 * @param array[]           $queue Queue.
	 * @return void
	 */
	private static function schedule( ProductDescriptor $d, array $queue ): void {
		if ( ! $queue ) {
			return;
		}
		$want = max( time() + 1, (int) min( array_column( $queue, 'next_at' ) ) );
		$hook = self::hook( $d );
		$at   = wp_next_scheduled( $hook );
		if ( false !== $at && $at <= $want ) {
			return;
		}
		if ( false !== $at ) {
			wp_unschedule_event( $at, $hook );
		}
		wp_schedule_single_event( $want, $hook );
	}

	/**
	 * Self-heal: schedule the retry event when entries wait but no event exists (deactivation, a lost or failed run).
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 */
	public static function heal( ProductDescriptor $d ): void {
		if ( ! wp_next_scheduled( self::hook( $d ) ) ) {
			self::schedule( $d, self::all( $d ) );
		}
	}

	/**
	 * Replace (or, with null, remove) the stored entry with this id, keeping every other stored entry.
	 *
	 * @param ProductDescriptor $d     Product.
	 * @param string            $id    Entry id.
	 * @param array|null        $entry New state.
	 * @param array|null        $state When given, the stored entry must still have this retries/next_at state.
	 * @return bool Whether the entry was found (in the expected state).
	 */
	private static function put( ProductDescriptor $d, string $id, ?array $entry, ?array $state = null ): bool {
		$queue = self::fresh( $d );
		foreach ( $queue as $i => $stored ) {
			if ( (string) ( $stored['id'] ?? '' ) !== $id ) {
				continue;
			}
			if ( null !== $state && ( (int) $stored['retries'] !== (int) $state['retries'] || (int) $stored['next_at'] !== (int) $state['next_at'] ) ) {
				return false;
			}
			if ( null === $entry ) {
				unset( $queue[ $i ] );
			} else {
				$queue[ $i ] = $entry;
			}
			update_option( self::option( $d ), array_values( $queue ), false );
			return true;
		}
		return false;
	}

	/**
	 * Cron callback: retry every due entry.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return array {sent:int, failed:int, dropped:int}
	 */
	public static function retry( ProductDescriptor $d ): array {
		$out   = array(
			'sent'    => 0,
			'failed'  => 0,
			'dropped' => 0,
		);
		$queue = self::fresh( $d );
		$ids   = false;
		foreach ( $queue as $i => $entry ) {
			if ( empty( $entry['id'] ) ) { // Queued before entries had ids.
				$queue[ $i ]['id'] = wp_generate_uuid4();
				$ids               = true;
			}
		}
		if ( $ids ) {
			update_option( self::option( $d ), $queue, false );
		}
		$setting = (string) SettingsStore::get( $d, (string) $d->alerts['webhook_url'], '' );
		$last    = count( self::DELAYS ) - 1;
		foreach ( $queue as $entry ) {
			if ( (int) $entry['next_at'] > time() ) {
				continue;
			}
			// Claim: store the next attempt before this one, so another run skips the entry and a run that dies here
			// neither sends it again at once nor retries it for ever.
			$claimed            = $entry;
			$claimed['retries'] = (int) $entry['retries'] + 1;
			$claimed['next_at'] = time() + self::DELAYS[ min( $claimed['retries'], $last ) ];
			if ( ! self::put( $d, (string) $entry['id'], $claimed, $entry ) ) {
				continue;
			}
			$drop = false;
			if ( ! SharedHooks::allowOutbound( 'webhook', $d->id, (string) $entry['alert_key'], ! empty( $entry['exempt'] ) ) ) {
				Logger::log(
					Logger::INFO,
					'alert.blocked',
					array(
						'object_type' => 'alert',
						'object_id'   => (string) $entry['alert_key'],
						'context'     => array(
							'channel' => 'webhook',
							'retry'   => true,
						),
					)
				); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
				$drop = true;
			} elseif ( empty( $entry['explicit'] ) && (string) $entry['url'] !== $setting ) {
				Logger::log(
					Logger::INFO,
					'alert.webhook_dropped',
					array(
						'object_type' => 'alert',
						'object_id'   => (string) $entry['alert_key'],
						'context'     => array( 'reason' => '' === $setting ? 'url_cleared' : 'url_changed' ),
					)
				); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
				$drop = true;
			} elseif ( $claimed['retries'] <= count( self::DELAYS ) && AlertDispatcher::deliverWebhook( $d, $entry ) ) {
				self::put( $d, (string) $entry['id'], null );
				++$out['sent'];
				continue;
			} elseif ( $claimed['retries'] >= count( self::DELAYS ) ) {
				Logger::log(
					Logger::ERROR,
					'alert.webhook_giving_up',
					array(
						'object_type' => 'alert',
						'object_id'   => (string) $entry['alert_key'],
						'context'     => array( 'event' => $entry['event'] ),
					)
				); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
				$drop = true;
			}
			if ( $drop ) {
				self::put( $d, (string) $entry['id'], null );
				++$out['dropped'];
				continue;
			}
			++$out['failed'];
		}
		self::schedule( $d, self::fresh( $d ) );
		return $out;
	}
}
