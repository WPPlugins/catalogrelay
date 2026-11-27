<?php
/**
 * Fingerprints and the plan hash chain.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Plan;

/**
 * Hash helpers. A fingerprint covers only the fields the product declares (R2), never the whole object.
 */
final class Fingerprint {

	/**
	 * Pre-state fingerprint of an object that does not exist: an operation with it applies only while the object is still
	 * absent ('' means "no precondition"). Never a hash value (64 hex characters).
	 */
	const ABSENT = 'absent';

	/**
	 * Fingerprint of declared fields.
	 *
	 * @param array $declaredFields Field => value map (already restricted to the declared fields).
	 * @return string 64 hex characters.
	 */
	public static function of( array $declaredFields ): string {
		return hash( 'sha256', Canonical::json( $declaredFields ) );
	}

	/**
	 * Hash of one plan operation.
	 *
	 * @param string $opType    Operation type.
	 * @param string $adapter   Adapter id.
	 * @param string $objectRef Object reference.
	 * @param array  $changes   List of {field, before, after}.
	 * @param string $preFp     Pre-state fingerprint.
	 * @param string $riskTags  Risk tags (comma separated).
	 * @return string
	 */
	public static function opHash( string $opType, string $adapter, string $objectRef, array $changes, string $preFp, string $riskTags ): string {
		return hash( 'sha256', Canonical::json( array( $opType, $adapter, $objectRef, $changes, $preFp, $riskTags ) ) );
	}

	/**
	 * Next link of the hash chain: chain_i = sha256(chain_{i-1} . op_hash_i); chain_0 is the empty string.
	 *
	 * @param string $previous Previous chain value.
	 * @param string $opHash   Operation hash.
	 * @return string
	 */
	public static function chain( string $previous, string $opHash ): string {
		return hash( 'sha256', $previous . $opHash );
	}
}
