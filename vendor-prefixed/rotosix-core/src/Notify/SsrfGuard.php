<?php
/**
 * SSRF protection for webhook targets (AC-006-4, CORE-NFR-03).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Notify;

use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;

/**
 * https only; every A/AAAA record must be a public address (no loopback, private, link-local, CGNAT, ULA, multicast,
 * documentation or IPv4-mapped/NAT64/6to4 forms of those), unless the host is on the product's allow-list filter.
 * The validated address is returned so the request can be pinned to it (CURLOPT_RESOLVE) against DNS rebinding.
 * isPublicIp() is the one address classifier of the products (CatalogRelay's image fetcher uses it too).
 */
final class SsrfGuard {

	const V4_BLOCKED = array(
		'0.0.0.0/8',
		'10.0.0.0/8',
		'100.64.0.0/10',
		'127.0.0.0/8',
		'169.254.0.0/16',
		'172.16.0.0/12',
		'192.0.0.0/24',
		'192.0.2.0/24',
		'192.88.99.0/24',
		'192.168.0.0/16',
		'198.18.0.0/15',
		'198.51.100.0/24',
		'203.0.113.0/24',
		'224.0.0.0/4',
		'240.0.0.0/4',
	);

	const V6_BLOCKED = array(
		'::/128',
		'::1/128',
		'100::/64',
		'2001:db8::/32',
		'64:ff9b:1::/48',
		'fc00::/7',
		'fe80::/10',
		'fec0::/10',
		'ff00::/8',
	);

	/**
	 * Whether an IP address is public (safe to call).
	 *
	 * @param string $ip IPv4 or IPv6 text.
	 * @return bool
	 */
	public static function isPublicIp( string $ip ): bool {
		$ip  = trim( $ip, '[] ' );
		$bin = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- invalid text simply is not public.
		if ( false === $bin ) {
			return false;
		}
		if ( 4 === strlen( $bin ) ) {
			foreach ( self::V4_BLOCKED as $cidr ) {
				if ( self::inCidr( $bin, $cidr ) ) {
					return false;
				}
			}
			return true;
		}
		// IPv4-mapped (::ffff:a.b.c.d), IPv4-translated (::ffff:0:a.b.c.d) and NAT64 (64:ff9b::/96) carry an IPv4 address.
		$prefix12 = substr( $bin, 0, 12 );
		if ( str_repeat( "\0", 10 ) . "\xff\xff" === $prefix12 || str_repeat( "\0", 8 ) . "\xff\xff\0\0" === $prefix12 || "\0\x64\xff\x9b" . str_repeat( "\0", 8 ) === $prefix12 ) {
			$v4 = inet_ntop( substr( $bin, 12 ) );
			return false !== $v4 && self::isPublicIp( $v4 );
		}
		// IPv4-compatible (::a.b.c.d, deprecated) together with the unspecified and loopback addresses: never public.
		if ( str_repeat( "\0", 12 ) === $prefix12 ) {
			return false;
		}
		// 6to4 (2002::/16) carries an IPv4 address in bytes 2-5.
		if ( "\x20\x02" === substr( $bin, 0, 2 ) ) {
			$v4 = inet_ntop( substr( $bin, 2, 4 ) );
			return false !== $v4 && self::isPublicIp( $v4 );
		}
		foreach ( self::V6_BLOCKED as $cidr ) {
			if ( self::inCidr( $bin, $cidr ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * CIDR match on packed addresses.
	 *
	 * @param string $bin  Packed address.
	 * @param string $cidr Range such as 10.0.0.0/8.
	 * @return bool
	 */
	private static function inCidr( string $bin, string $cidr ): bool {
		list( $net, $bits ) = explode( '/', $cidr );
		$net_bin            = inet_pton( $net );
		if ( false === $net_bin || strlen( $net_bin ) !== strlen( $bin ) ) {
			return false;
		}
		$bits  = (int) $bits;
		$bytes = intdiv( $bits, 8 );
		if ( substr( $bin, 0, $bytes ) !== substr( $net_bin, 0, $bytes ) ) {
			return false;
		}
		$rest = $bits % 8;
		if ( 0 === $rest ) {
			return true;
		}
		$mask = ( 0xFF << ( 8 - $rest ) ) & 0xFF;
		return ( ord( $bin[ $bytes ] ) & $mask ) === ( ord( $net_bin[ $bytes ] ) & $mask );
	}

	/**
	 * Pure decision for a URL given its resolved addresses.
	 *
	 * @param string   $url         Target URL.
	 * @param string[] $ips         Every address the host resolves to.
	 * @param bool     $allowlisted Whether the host is on the allow-list.
	 * @return array {ok:bool, reason:string, host:string, port:int, ip:string}
	 */
	public static function evaluate( string $url, array $ips, bool $allowlisted = false ): array {
		$fail  = static function ( string $reason, string $host = '', int $port = 0 ): array {
			return array(
				'ok'     => false,
				'reason' => $reason,
				'host'   => $host,
				'port'   => $port,
				'ip'     => '',
			);
		};
		$parts = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- also used without WordPress.
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return $fail( 'invalid_url' );
		}
		if ( 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) ) {
			return $fail( 'not_https' );
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return $fail( 'credentials_in_url' );
		}
		$host = strtolower( trim( (string) $parts['host'], '[]' ) );
		$port = isset( $parts['port'] ) ? (int) $parts['port'] : 443;
		if ( ! $ips ) {
			return $fail( 'unresolvable', $host, $port );
		}
		if ( ! $allowlisted ) {
			foreach ( $ips as $ip ) {
				if ( ! self::isPublicIp( (string) $ip ) ) {
					return $fail( 'private_address', $host, $port );
				}
			}
		}
		return array(
			'ok'     => true,
			'reason' => '',
			'host'   => $host,
			'port'   => $port,
			'ip'     => (string) reset( $ips ),
		);
	}

	/**
	 * Resolve a host to all its A and AAAA addresses.
	 *
	 * @param ProductDescriptor $d    Product.
	 * @param string            $host Host.
	 * @return string[]
	 */
	public static function resolve( ProductDescriptor $d, string $host ): array {
		if ( false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return array( $host );
		}
		if ( defined( 'ROTOSIX_TESTING' ) && ROTOSIX_TESTING ) {
			$forced = apply_filters( $d->prefix . 'core_webhook_resolve', null, $host );
			if ( is_array( $forced ) ) {
				return array_values( array_map( 'strval', $forced ) );
			}
		}
		$ips = array();
		$rec = function_exists( 'dns_get_record' ) ? @dns_get_record( $host, DNS_A | DNS_AAAA ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- DNS failures are "unresolvable".
		foreach ( is_array( $rec ) ? $rec : array() as $r ) {
			if ( ! empty( $r['ip'] ) ) {
				$ips[] = $r['ip'];
			} elseif ( ! empty( $r['ipv6'] ) ) {
				$ips[] = $r['ipv6'];
			}
		}
		if ( ! $ips ) {
			$v4  = gethostbynamel( $host );
			$ips = is_array( $v4 ) ? $v4 : array();
		}
		return array_values( array_unique( $ips ) );
	}

	/**
	 * Check a webhook URL for a product (DNS lookup included).
	 *
	 * The webhook is sent with wp_safe_remote_post(), which only connects over IPv4: it refuses IPv6 literals and hosts
	 * without an A record. Such targets fail with reason ipv6_only, and the returned address is an IPv4 one.
	 *
	 * @param ProductDescriptor $d   Product.
	 * @param string            $url URL.
	 * @return array See evaluate(), plus allowlisted (bool).
	 */
	public static function check( ProductDescriptor $d, string $url ): array {
		$parts = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		$host  = is_array( $parts ) && ! empty( $parts['host'] ) ? strtolower( trim( (string) $parts['host'], '[]' ) ) : '';
		if ( '' === $host || ! is_array( $parts ) || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) ) {
			return self::evaluate( $url, array() ) + array( 'allowlisted' => false );
		}
		$allow       = (array) apply_filters( $d->prefix . 'core_webhook_host_allowlist', array(), $host );
		$list        = array_map( 'strtolower', array_map( 'strval', $allow ) );
		$allowlisted = in_array( $host, $list, true );
		$ips         = self::resolve( $d, $host );
		$out         = self::evaluate( $url, $ips, $allowlisted ) + array( 'allowlisted' => $allowlisted );
		if ( ! $out['ok'] ) {
			return $out;
		}
		foreach ( $ips as $ip ) {
			if ( false !== filter_var( (string) $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
				$out['ip'] = (string) $ip;
				return $out;
			}
		}
		$out['ok']     = false;
		$out['reason'] = 'ipv6_only';
		$out['ip']     = '';
		return $out;
	}

	/**
	 * http_api_curl action: pin the connection to the address that was validated (a DNS answer that changes between the check
	 * and the request cannot redirect the request to an internal address).
	 *
	 * A proxy resolves the host itself, so the pin only holds on a direct connection: unless WordPress' own proxy setting
	 * (WP_PROXY_*, already applied by Requests) covers the URL, a proxy that libcurl would take from the environment
	 * (http_proxy, https_proxy, all_proxy) is switched off for the pinned request.
	 *
	 * @param mixed  $handle Curl handle (resource or CurlHandle).
	 * @param array  $args   Request args (carries rotosix_pin).
	 * @param string $url    Request URL.
	 * @return void
	 */
	public static function pinCurl( $handle, $args, $url = '' ): void {
		if ( empty( $args['rotosix_pin'] ) || ! is_array( $args['rotosix_pin'] ) ) {
			return;
		}
		$pin  = $args['rotosix_pin'];
		$ip   = false !== strpos( (string) $pin['ip'], ':' ) ? '[' . trim( (string) $pin['ip'], '[]' ) . ']' : (string) $pin['ip'];
		$host = false !== strpos( (string) $pin['host'], ':' ) ? '[' . $pin['host'] . ']' : (string) $pin['host'];
		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- the only way to pin the resolved address.
		curl_setopt( $handle, CURLOPT_RESOLVE, array( $pin['host'] . ':' . (int) $pin['port'] . ':' . $ip ) );
		$proxy = new \WP_HTTP_Proxy();
		if ( ! ( $proxy->is_enabled() && $proxy->send_through_proxy( '' !== (string) $url ? (string) $url : 'http://' . $host . '/' ) ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- "" disables a proxy from the environment.
			curl_setopt( $handle, CURLOPT_PROXY, '' );
		}
	}
}
