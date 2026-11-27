<?php
/**
 * Write entry point registry.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Loader;

use Rotosix\CatalogRelay\Vendor\Core\Exception\InvalidArgument;

/**
 * Every write entry point (admin-post, admin-ajax, REST, CLI write command) is registered here.
 * Registration without a capability and a nonce action (or permission callback) is refused, so a single
 * test can iterate all(): CORE-NFR-03.
 */
final class EntryPointRegistry {

	const TYPES = array( 'admin_post', 'ajax', 'rest', 'cli' );

	/**
	 * Registered definitions.
	 *
	 * @var array<int,array>
	 */
	private static $entries = array();

	/**
	 * Register an entry point.
	 *
	 * Keys: type (admin_post|ajax|rest|cli), name (action or route), capability, callback,
	 * nonce_action (admin_post/ajax), nonce_field (default _wpnonce), permission_callback (rest).
	 *
	 * @param array $def Definition.
	 * @return void
	 * @throws InvalidArgument When security parameters are missing.
	 */
	public static function add( array $def ): void {
		$def += array(
			'nonce_field' => '_wpnonce',
			'type'        => 'admin_post',
		);
		if ( ! in_array( $def['type'], self::TYPES, true ) ) {
			throw new InvalidArgument( 'Unknown entry point type.' );
		}
		if ( empty( $def['name'] ) || ! is_callable( $def['callback'] ?? null ) ) {
			throw new InvalidArgument( 'Entry point needs a name and a callable callback.' );
		}
		if ( empty( $def['capability'] ) || ! is_string( $def['capability'] ) ) {
			throw new InvalidArgument( 'Entry point needs a capability.' );
		}
		if ( in_array( $def['type'], array( 'admin_post', 'ajax' ), true ) && empty( $def['nonce_action'] ) ) {
			throw new InvalidArgument( 'Entry point needs a nonce action.' );
		}
		if ( 'rest' === $def['type'] ) {
			$perm = $def['permission_callback'] ?? null;
			if ( ! is_callable( $perm ) || '__return_true' === $perm ) {
				throw new InvalidArgument( 'REST entry point needs a real permission_callback.' );
			}
		}
		self::$entries[] = $def;
		if ( 'admin_post' === $def['type'] ) {
			add_action( 'admin_post_' . $def['name'], self::guard( $def ) );
		} elseif ( 'ajax' === $def['type'] ) {
			add_action( 'wp_ajax_' . $def['name'], self::guard( $def ) );
		}
	}

	/**
	 * All registered entry points.
	 *
	 * @return array<int,array>
	 */
	public static function all(): array {
		return self::$entries;
	}

	/**
	 * Forget all registrations (tests).
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$entries = array();
	}

	/**
	 * Wrap the callback with capability and nonce checks. Denial happens before any callback code runs.
	 *
	 * @param array $def Definition.
	 * @return callable
	 */
	private static function guard( array $def ): callable {
		return static function () use ( $def ) {
			if ( ! current_user_can( $def['capability'] ) ) {
				wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'catalogrelay' ), '', array( 'response' => 403 ) );
			}
			$field = $def['nonce_field'];
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the nonce is verified right below.
			$nonce = isset( $_REQUEST[ $field ] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST[ $field ] ) ) : '';
			if ( ! wp_verify_nonce( $nonce, $def['nonce_action'] ) ) {
				wp_die( esc_html__( 'The page has expired. Please refresh and try again.', 'catalogrelay' ), '', array( 'response' => 403 ) );
			}
			call_user_func( $def['callback'] );
		};
	}
}
