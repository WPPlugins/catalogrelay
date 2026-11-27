<?php
/**
 * Built-in adapter for WordPress options.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Ledger;

use Rotosix\CatalogRelay\Vendor\Core\Exception\RestoreFailed;
use Rotosix\CatalogRelay\Vendor\Core\Plan\Canonical;
use Rotosix\CatalogRelay\Vendor\Core\Plan\DryRunGuard;
use Rotosix\CatalogRelay\Vendor\Core\Plan\Fingerprint;
use Rotosix\CatalogRelay\Vendor\Core\Settings\Dot;

/**
 * Reference is the option name. By default the whole value is snapshotted and fingerprinted; with declared dot-path fields
 * (for array options) only those fields are fingerprinted and restored, so unrelated changes by others are not conflicts.
 */
final class OptionAdapter implements SnapshotFingerprintInterface {

	/**
	 * Adapter id.
	 *
	 * @var string
	 */
	private $id;

	/**
	 * Declared fields (dot paths) or empty for the whole value.
	 *
	 * @var string[]
	 */
	private $fields;

	/**
	 * Constructor.
	 *
	 * @param string[] $fields Dot-path fields to fingerprint/restore (empty = whole value).
	 * @param string   $id     Adapter id.
	 */
	public function __construct( array $fields = array(), string $id = 'option' ) {
		$this->fields = $fields;
		$this->id     = $id;
	}

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id(): string {
		return $this->id;
	}

	/**
	 * Capabilities.
	 *
	 * @return string[]
	 */
	public function capabilities(): array {
		return array( 'capture', 'fingerprint', 'restore' );
	}

	/**
	 * Read the stored value: from the database, since the option caches of a long-running process (autoloaded options,
	 * "notoptions") do not see what another process wrote.
	 *
	 * @param string $ref Option name.
	 * @return array {exists:bool, value:mixed}
	 */
	private function read( string $ref ): array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $wpdb->options, $ref ) );
		return $row ? array( true, maybe_unserialize( $row->option_value ) ) : array( false, null );
	}

	/**
	 * Drop the cached copies of an option, so that update_option() and delete_option() compare with the stored value.
	 *
	 * @param string $ref Option name.
	 * @return void
	 */
	private function forget( string $ref ): void {
		wp_cache_delete( $ref, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'alloptions', 'options' );
	}

	/**
	 * Whether an array option holds none of the declared fields: for a field-scoped adapter that is "absent".
	 *
	 * @param mixed $value Option value.
	 * @return bool
	 */
	private function noneDeclared( $value ): bool {
		if ( ! $this->fields || ! is_array( $value ) ) {
			return false;
		}
		foreach ( $this->fields as $path ) {
			if ( Dot::has( $value, $path ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The part of a value that is snapshotted/fingerprinted.
	 *
	 * @param mixed $value Option value.
	 * @return mixed
	 */
	private function declared( $value ) {
		if ( ! $this->fields || ! is_array( $value ) ) {
			return $value;
		}
		$out = array();
		foreach ( $this->fields as $path ) {
			$out[ $path ] = Dot::has( $value, $path ) ? Dot::get( $value, $path ) : Canonical::NULL_SENTINEL . ':absent';
		}
		return $out;
	}

	/**
	 * Fingerprint of a stored state.
	 *
	 * @param bool  $exists Whether the option exists.
	 * @param mixed $value  Its value.
	 * @return string|null
	 */
	private function fp( bool $exists, $value ): ?string {
		return $exists && ! $this->noneDeclared( $value ) ? Fingerprint::of( array( 'value' => $this->declared( $value ) ) ) : null;
	}

	/**
	 * Snapshot.
	 *
	 * @param string $ref Option name.
	 * @return array|null
	 */
	public function capture( string $ref ): ?array {
		list( $exists, $value ) = $this->read( $ref );
		if ( ! $exists || $this->noneDeclared( $value ) ) {
			return null;
		}
		return SnapshotCodec::withPhp( array( 'value' => $this->declared( $value ) ), 'value' );
	}

	/**
	 * Fingerprint of the declared part.
	 *
	 * @param string $ref Option name.
	 * @return string|null
	 */
	public function fingerprint( string $ref ): ?string {
		list( $exists, $value ) = $this->read( $ref );
		return $this->fp( $exists, $value );
	}

	/**
	 * Fingerprint of a snapshot (capture() already holds the declared part).
	 *
	 * @param array $snapshot Snapshot.
	 * @return string
	 */
	public function fingerprintOf( array $snapshot ): string {
		return Fingerprint::of( array( 'value' => SnapshotCodec::phpValue( $snapshot, 'value' ) ) );
	}

	/**
	 * Restore.
	 *
	 * @param string $ref      Option name.
	 * @param array  $snapshot Snapshot (empty = delete the option; with declared fields: remove them, and delete the
	 *                         option only when nothing else is left).
	 * @return void
	 * @throws RestoreFailed When the option cannot be put back.
	 */
	public function restore( string $ref, array $snapshot ): void {
		DryRunGuard::assertWritable( 'OptionAdapter::restore' );
		$this->forget( $ref );
		list( $exists, $current ) = $this->read( $ref );
		$current                  = $exists && is_array( $current ) ? $current : array();
		if ( ! $snapshot ) {
			$rest = array();
			if ( $this->fields ) {
				$rest = $current;
				foreach ( $this->fields as $path ) {
					$rest = Dot::unset( $rest, $path ); // What others added to the option stays.
				}
			}
			if ( $rest ) {
				update_option( $ref, $rest );
			} else {
				delete_option( $ref );
			}
			if ( null !== $this->fingerprint( $ref ) ) {
				throw new RestoreFailed( 'Could not delete option ' . $ref );
			}
			return;
		}
		$saved = SnapshotCodec::phpValue( $snapshot, 'value' );
		if ( $this->fields && is_array( $saved ) ) { // A value that was no array is put back as it was.
			$target = $current;
			foreach ( $this->fields as $path ) {
				$value = $saved[ $path ] ?? null;
				if ( Canonical::NULL_SENTINEL . ':absent' === $value ) {
					$target = Dot::unset( $target, $path );
				} elseif ( array_key_exists( $path, $target ) ) {
					$target[ $path ] = $value; // A flat "a.b" key, which Dot::get() reads first.
				} else {
					$target = Dot::set( $target, $path, $value );
				}
			}
			$saved = $target;
		}
		update_option( $ref, $saved );
		if ( $this->fingerprint( $ref ) !== $this->fp( true, $saved ) ) {
			throw new RestoreFailed( 'Option ' . $ref . ' does not match its snapshot after restoring.' );
		}
	}
}
