<?php
/**
 * Personal data helpers for the log.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Log;

/**
 * Email masking and subject hashing (no personal data bodies in logs).
 */
final class Redactor {

	/**
	 * Mask an email address: alice@example.com becomes a***@example.com.
	 *
	 * @param string $email Email.
	 * @return string
	 */
	public static function maskEmail( string $email ): string {
		$email = trim( $email );
		$at    = strrpos( $email, '@' );
		if ( false === $at || 0 === $at ) {
			return '***';
		}
		return mb_substr( $email, 0, 1, 'UTF-8' ) . '***' . substr( $email, $at ); // The first character, not byte.
	}

	/**
	 * Stable pseudonymous key for locating an email in the log (privacy export/erase).
	 *
	 * @param string $email Email.
	 * @return string 40 hex chars.
	 */
	public static function subjectHash( string $email ): string {
		return substr( hash_hmac( 'sha256', strtolower( trim( $email ) ), wp_salt( 'auth' ) ), 0, 40 );
	}
}
