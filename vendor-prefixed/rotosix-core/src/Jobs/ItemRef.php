<?php
/**
 * Work item reference.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Jobs;

/**
 * One item of a chunk: a stable key (idempotency marker) and the data needed to process it.
 */
final class ItemRef {

	/**
	 * Key, at most 128 characters.
	 *
	 * @var string
	 */
	public $key;

	/**
	 * Payload.
	 *
	 * @var array
	 */
	public $payload;

	/**
	 * Constructor.
	 *
	 * @param string $key     Key (longer keys are hashed by ItemKey::of()).
	 * @param array  $payload Payload.
	 */
	public function __construct( string $key, array $payload = array() ) {
		$this->key     = ItemKey::of( $key );
		$this->payload = $payload;
	}
}
