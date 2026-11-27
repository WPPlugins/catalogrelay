<?php
/**
 * Email and webhook alerts (CORE-FR-006).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Notify;

use Rotosix\CatalogRelay\Vendor\Core\Loader\Container;
use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;
use Rotosix\CatalogRelay\Vendor\Core\Loader\SharedHooks;
use Rotosix\CatalogRelay\Vendor\Core\Log\Logger;
use Rotosix\CatalogRelay\Vendor\Core\Settings\SettingsStore;

/**
 * send() asks rotosix_core_allow_outbound before every channel (a "no" is logged as alert.blocked and never queued),
 * de-duplicates email per alert key for 24 hours, and delivers webhooks through the SSRF guard with an HMAC signature.
 */
final class AlertDispatcher {

	const DEDUPE_TTL = DAY_IN_SECONDS;

	/**
	 * Send an alert through the configured channels of the bound product.
	 *
	 * @param string $key     Alert key (de-duplication and logging).
	 * @param string $level   info|warning|error|critical.
	 * @param array  $payload subject, message (email body); event, object_id (webhook).
	 * @param array  $opts    exempt (bool): the product declares the alert as not affected by neutralisation; to (email); url (webhook).
	 * @return array {email:string, webhook:string, suppressed:int}
	 */
	public static function send( string $key, string $level, array $payload, array $opts = array() ): array {
		return self::sendFor( Container::requireCurrent(), $key, $level, $payload, $opts );
	}

	/**
	 * send() for an explicit product.
	 *
	 * @param ProductDescriptor $d       Product.
	 * @param string            $key     Alert key.
	 * @param string            $level   Level.
	 * @param array             $payload Payload.
	 * @param array             $opts    Options.
	 * @return array
	 */
	public static function sendFor( ProductDescriptor $d, string $key, string $level, array $payload, array $opts = array() ): array {
		$exempt = ! empty( $opts['exempt'] );
		$result = array(
			'email'      => 'skipped',
			'webhook'    => 'skipped',
			'suppressed' => 0,
		);
		$email  = ! array_key_exists( 'email', $opts ) || $opts['email'];
		$hook   = ! array_key_exists( 'webhook', $opts ) || $opts['webhook'];
		if ( $email ) {
			$result['email'] = self::email( $d, $key, $level, $payload, $opts, $exempt, $result['suppressed'] );
		}
		$url = (string) ( $opts['url'] ?? SettingsStore::get( $d, (string) $d->alerts['webhook_url'], '' ) );
		if ( $hook && '' !== $url ) {
			$result['webhook'] = self::webhook( $d, $key, $payload, $url, $exempt, isset( $opts['url'] ) );
		}
		return $result;
	}

	/**
	 * Alert recipient: the configured address, else the site administrator.
	 *
	 * @param ProductDescriptor $d    Product.
	 * @param string            $over Explicit recipient.
	 * @return string
	 */
	public static function recipient( ProductDescriptor $d, string $over = '' ): string {
		$candidate = '' !== $over ? $over : (string) SettingsStore::get( $d, (string) $d->alerts['email'], '' );
		if ( '' !== $candidate && is_email( $candidate ) ) {
			return $candidate;
		}
		return (string) get_option( 'admin_email' );
	}

	/**
	 * Name of the de-duplication transient.
	 *
	 * @param ProductDescriptor $d   Product.
	 * @param string            $key Alert key.
	 * @return string
	 */
	public static function dedupeName( ProductDescriptor $d, string $key ): string {
		return $d->prefix . 'alert_' . md5( $key );
	}

	/**
	 * How many sends of this key were suppressed in the current 24 hour window.
	 *
	 * @param ProductDescriptor $d   Product.
	 * @param string            $key Alert key.
	 * @return int
	 */
	public static function suppressedCount( ProductDescriptor $d, string $key ): int {
		$state = get_transient( self::dedupeName( $d, $key ) );
		return is_array( $state ) ? (int) ( $state['suppressed'] ?? 0 ) : 0;
	}

	/**
	 * Email channel.
	 *
	 * @param ProductDescriptor $d          Product.
	 * @param string            $key        Key.
	 * @param string            $level      Level.
	 * @param array             $payload    Payload.
	 * @param array             $opts       Options.
	 * @param bool              $exempt     Exempt flag.
	 * @param int               $suppressed Output: suppressed count.
	 * @return string sent|suppressed|blocked|failed
	 */
	private static function email( ProductDescriptor $d, string $key, string $level, array $payload, array $opts, bool $exempt, int &$suppressed ): string {
		if ( ! SharedHooks::allowOutbound( 'email', $d->id, $key, $exempt ) ) {
			Logger::log(
				Logger::INFO,
				'alert.blocked',
				array(
					'object_type' => 'alert',
					'object_id'   => $key,
					'context'     => array(
						'channel' => 'email',
						'level'   => $level,
					),
				)
			); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
			return 'blocked';
		}
		$name  = self::dedupeName( $d, $key );
		$state = get_transient( $name );
		if ( is_array( $state ) ) {
			++$state['suppressed'];
			$left = max( 1, (int) $state['until'] - time() );
			set_transient( $name, $state, $left );
			$suppressed = (int) $state['suppressed'];
			Logger::log(
				Logger::INFO,
				'alert.suppressed',
				array(
					'object_type' => 'alert',
					'object_id'   => $key,
					'context'     => array( 'suppressed' => $suppressed ),
				)
			); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
			return 'suppressed';
		}
		$to      = self::recipient( $d, (string) ( $opts['to'] ?? '' ) );
		$subject = sprintf( '[%s] %s: %s', wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ), strtoupper( $level ), (string) ( $payload['subject'] ?? $key ) );
		$sent    = wp_mail( $to, $subject, (string) ( $payload['message'] ?? '' ) );
		if ( ! $sent ) {
			Logger::log(
				Logger::ERROR,
				'alert.email_failed',
				array(
					'object_type' => 'alert',
					'object_id'   => $key,
				)
			);
			return 'failed';
		}
		set_transient(
			$name,
			array(
				'suppressed' => 0,
				'until'      => time() + self::DEDUPE_TTL,
			),
			self::DEDUPE_TTL
		);
		return 'sent';
	}

	/**
	 * Webhook channel.
	 *
	 * @param ProductDescriptor $d        Product.
	 * @param string            $key      Key.
	 * @param array             $payload  Payload.
	 * @param string            $url      Target.
	 * @param bool              $exempt   Exempt flag.
	 * @param bool              $explicit Whether the caller passed the target (else it is the webhook URL setting).
	 * @return string sent|queued|blocked|rejected|skipped|failed
	 */
	private static function webhook( ProductDescriptor $d, string $key, array $payload, string $url, bool $exempt, bool $explicit = false ): string {
		if ( ! SharedHooks::allowOutbound( 'webhook', $d->id, $key, $exempt ) ) {
			Logger::log(
				Logger::INFO,
				'alert.blocked',
				array(
					'object_type' => 'alert',
					'object_id'   => $key,
					'context'     => array( 'channel' => 'webhook' ),
				)
			); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
			return 'blocked';
		}
		// Without a secret nothing is ever sent unsigned, and a retry cannot change that: not queued.
		if ( '' === (string) SettingsStore::get( $d, (string) $d->alerts['webhook_secret'], '' ) ) {
			self::logSkipped( $key, 'no_secret' );
			return 'skipped';
		}
		$entry = array(
			'alert_key' => $key,
			'exempt'    => $exempt,
			'url'       => $url,
			'explicit'  => $explicit,
			'event'     => (string) ( $payload['event'] ?? $key ),
			'object_id' => (string) ( $payload['object_id'] ?? '' ),
			'time'      => gmdate( 'c' ),
		);
		$check = SsrfGuard::check( $d, $url );
		// A refused target is refused for good; a host that does not resolve right now may resolve on a retry.
		if ( ! $check['ok'] && 'unresolvable' !== $check['reason'] ) {
			Logger::log(
				Logger::WARNING,
				'alert.webhook_rejected',
				array(
					'object_type' => 'alert',
					'object_id'   => $key,
					'context'     => array( 'reason' => $check['reason'] ),
				)
			); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
			return 'rejected';
		}
		if ( self::deliverWebhook( $d, $entry, $check ) ) {
			return 'sent';
		}
		return WebhookQueue::add( $d, $entry ) ? 'queued' : 'failed';
	}

	/**
	 * Log a delivery attempt that was not made.
	 *
	 * @param string $key    Alert key.
	 * @param string $reason Reason.
	 * @return void
	 */
	private static function logSkipped( string $key, string $reason ): void {
		Logger::log(
			Logger::WARNING,
			'alert.webhook_skipped',
			array(
				'object_type' => 'alert',
				'object_id'   => $key,
				'context'     => array( 'reason' => $reason ),
			)
		); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
	}

	/**
	 * Body of a webhook: nothing but the event type, object id, time and site URL (AC-006-5).
	 *
	 * @param array $entry Queue entry.
	 * @return string JSON.
	 */
	public static function webhookBody( array $entry ): string {
		return (string) wp_json_encode(
			array(
				'event'     => (string) $entry['event'],
				'object_id' => (string) $entry['object_id'],
				'time'      => (string) $entry['time'],
				'site_url'  => site_url(),
			),
			JSON_UNESCAPED_SLASHES
		);
	}

	/**
	 * One delivery attempt. Validates the target (unless the caller just did) and pins the connection to the validated
	 * address. wp_safe_remote_post() is told, for this request only, that the validated host may use its port and, when
	 * the host is on the allow-list, that it is external: what SsrfGuard accepts is what the request may reach.
	 *
	 * @param ProductDescriptor $d     Product.
	 * @param array             $entry Queue entry.
	 * @param array|null        $check SsrfGuard::check() of the entry's URL, null to check it here.
	 * @return bool
	 */
	public static function deliverWebhook( ProductDescriptor $d, array $entry, ?array $check = null ): bool {
		$secret = (string) SettingsStore::get( $d, (string) $d->alerts['webhook_secret'], '' );
		if ( '' === $secret ) {
			self::logSkipped( (string) $entry['alert_key'], 'no_secret' );
			return false;
		}
		$check = null === $check ? SsrfGuard::check( $d, (string) $entry['url'] ) : $check;
		if ( ! $check['ok'] ) {
			self::logSkipped( (string) $entry['alert_key'], (string) $check['reason'] );
			return false;
		}
		if ( ! has_action( 'http_api_curl', array( SsrfGuard::class, 'pinCurl' ) ) ) {
			add_action( 'http_api_curl', array( SsrfGuard::class, 'pinCurl' ), 10, 3 );
		}
		$host     = (string) $check['host'];
		$port     = (int) $check['port'];
		$ports    = static function ( $allowed, $req_host ) use ( $host, $port ) {
			if ( is_array( $allowed ) && strtolower( trim( (string) $req_host, '.' ) ) === trim( $host, '.' ) && ! in_array( $port, $allowed, true ) ) {
				$allowed[] = $port;
			}
			return $allowed;
		};
		$external = static function ( $is_external, $req_host ) use ( $host ) {
			return $is_external || strtolower( trim( (string) $req_host, '.' ) ) === trim( $host, '.' );
		};
		add_filter( 'http_allowed_safe_ports', $ports, 10, 2 );
		if ( ! empty( $check['allowlisted'] ) ) {
			add_filter( 'http_request_host_is_external', $external, 10, 2 );
		}
		$body = self::webhookBody( $entry );
		$ts   = (string) time();
		try {
			$res = wp_safe_remote_post(
				(string) $entry['url'],
				array(
					'timeout'     => 5,
					'redirection' => 0,
					'body'        => $body,
					'headers'     => array(
						'Content-Type'        => 'application/json',
						'X-Rotosix-Timestamp' => $ts,
						'X-Rotosix-Signature' => 'sha256=' . hash_hmac( 'sha256', $ts . '.' . $body, $secret ),
					),
					'rotosix_pin' => array(
						'host' => $host,
						'port' => $port,
						'ip'   => $check['ip'],
					),
				)
			);
		} finally {
			remove_filter( 'http_allowed_safe_ports', $ports, 10 );
			remove_filter( 'http_request_host_is_external', $external, 10 );
		}
		$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
		if ( $code >= 200 && $code < 300 ) {
			return true;
		}
		Logger::log(
			Logger::WARNING,
			'alert.webhook_failed',
			array(
				'object_type' => 'alert',
				'object_id'   => (string) $entry['alert_key'],
				'context'     => is_wp_error( $res ) ? array(
					'reason'  => $res->get_error_code(),
					'message' => $res->get_error_message(),
				) : array( 'status' => $code ),
			)
		); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
		return false;
	}
}
