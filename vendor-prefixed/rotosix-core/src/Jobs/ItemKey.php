<?php
/**
 * Item key normalisation.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Jobs;

/**
 * job_items.item_key is varchar(128): longer keys are replaced by their sha1 (prefixed so it cannot collide with a short key).
 */
final class ItemKey {

	/**
	 * Normalise a key.
	 *
	 * @param string $key Raw key.
	 * @return string
	 */
	public static function of( string $key ): string {
		return strlen( $key ) <= 128 ? $key : 'sha1:' . sha1( $key );
	}
}
