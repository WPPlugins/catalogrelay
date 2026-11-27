<?php
/**
 * IP address classification for outbound requests (P09-FR-008, NFR-005, design 6.7).
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Images;

use Rotosix\CatalogRelay\Vendor\Core\Notify\SsrfGuard;

/**
 * An address is public only when it is in none of the private, loopback, link-local (cloud metadata 169.254.169.254),
 * carrier-grade NAT, documentation, benchmarking, multicast and reserved ranges. IPv4-mapped, NAT64 and 6to4 IPv6
 * addresses are judged by the IPv4 address inside. The ranges are the library's (SsrfGuard::isPublicIp(), also used for
 * webhooks), so both share one classifier. Pure PHP, no WordPress needed.
 */
final class IpGuard {

	/**
	 * Whether the address may be contacted.
	 *
	 * @param string $ip Address (v4 or v6, no brackets).
	 * @return bool
	 */
	public static function isPublic( string $ip ): bool {
		return SsrfGuard::isPublicIp( $ip );
	}
}
