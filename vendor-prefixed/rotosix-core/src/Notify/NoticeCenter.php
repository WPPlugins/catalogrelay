<?php
/**
 * Admin notices (AC-006-1).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Notify;

use Rotosix\CatalogRelay\Vendor\Core\Loader\Container;
use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;

/**
 * Leveled, dismissible notices. Active notices live in the option {prefix}notice_state; each incident has a token. A user's
 * dismissal ({prefix}dismissed_notices user meta) remembers the token, so the same incident stays dismissed, while a notice
 * that is resolved and later raised again (a new incident) shows up again.
 */
final class NoticeCenter {

	const LEVELS = array( 'error', 'warning', 'info', 'success' );

	/**
	 * Raise (or keep) a notice of the bound product.
	 *
	 * @param string $key     Notice key.
	 * @param string $level   error|warning|info|success.
	 * @param string $message Plain text message (escaped on output).
	 * @param array  $opts    capability (default: the product capability).
	 * @return void
	 */
	public static function raise( string $key, string $level, string $message, array $opts = array() ): void {
		self::raiseFor( Container::requireCurrent(), $key, $level, $message, $opts );
	}

	/**
	 * Mark a notice as resolved (the next raise() is a new incident).
	 *
	 * @param string $key Notice key.
	 * @return void
	 */
	public static function resolve( string $key ): void {
		self::resolveFor( Container::requireCurrent(), $key );
	}

	/**
	 * State option name.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return string
	 */
	private static function option( ProductDescriptor $d ): string {
		return $d->prefix . 'notice_state';
	}

	/**
	 * Active notices.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return array<string,array>
	 */
	public static function active( ProductDescriptor $d ): array {
		$state = get_option( self::option( $d ), array() );
		return is_array( $state ) ? $state : array();
	}

	/**
	 * raise() for an explicit product.
	 *
	 * @param ProductDescriptor $d       Product.
	 * @param string            $key     Key.
	 * @param string            $level   Level.
	 * @param string            $message Message.
	 * @param array             $opts    Options.
	 * @return void
	 */
	public static function raiseFor( ProductDescriptor $d, string $key, string $level, string $message, array $opts = array() ): void {
		$level = in_array( $level, self::LEVELS, true ) ? $level : 'info';
		$state = self::active( $d );
		$cap   = (string) ( $opts['capability'] ?? $d->capability );
		if ( isset( $state[ $key ] ) ) {
			$old = $state[ $key ];
			if ( $old['level'] === $level && $old['message'] === $message && $old['capability'] === $cap ) {
				return; // Same incident, nothing changes.
			}
			$state[ $key ] = array_merge(
				$old,
				array(
					'level'      => $level,
					'message'    => $message,
					'capability' => $cap,
				)
			); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
		} else {
			$state[ $key ] = array(
				'level'      => $level,
				'message'    => $message,
				'capability' => $cap,
				'token'      => wp_generate_password( 12, false ),
				'since'      => time(),
			);
		}
		update_option( self::option( $d ), $state, false );
	}

	/**
	 * resolve() for an explicit product.
	 *
	 * @param ProductDescriptor $d   Product.
	 * @param string            $key Key.
	 * @return void
	 */
	public static function resolveFor( ProductDescriptor $d, string $key ): void {
		$state = self::active( $d );
		if ( isset( $state[ $key ] ) ) {
			unset( $state[ $key ] );
			update_option( self::option( $d ), $state, false );
		}
	}

	/**
	 * Record a dismissal for a user.
	 *
	 * @param ProductDescriptor $d       Product.
	 * @param int               $user_id User.
	 * @param string            $key     Notice key.
	 * @return bool
	 */
	public static function dismiss( ProductDescriptor $d, int $user_id, string $key ): bool {
		$state = self::active( $d );
		if ( ! isset( $state[ $key ] ) || $user_id < 1 ) {
			return false;
		}
		$meta                          = get_user_meta( $user_id, $d->prefix . 'dismissed_notices', true );
		$meta                          = is_array( $meta ) ? $meta : array();
		$meta[ self::metaKey( $key ) ] = $state[ $key ]['token'];
		update_user_meta( $user_id, $d->prefix . 'dismissed_notices', $meta );
		return true;
	}

	/**
	 * Key of a dismissal in the user meta: user meta is shared by all sites of a network, notices are per site.
	 *
	 * @param string $key Notice key.
	 * @return string
	 */
	private static function metaKey( string $key ): string {
		return get_current_blog_id() . ':' . $key;
	}

	/**
	 * Notices a user should see now.
	 *
	 * @param ProductDescriptor $d       Product.
	 * @param int               $user_id User.
	 * @return array<string,array>
	 */
	public static function visibleFor( ProductDescriptor $d, int $user_id ): array {
		$meta = get_user_meta( $user_id, $d->prefix . 'dismissed_notices', true );
		$meta = is_array( $meta ) ? $meta : array();
		$out  = array();
		foreach ( self::active( $d ) as $key => $notice ) {
			if ( ! user_can( $user_id, (string) $notice['capability'] ) ) {
				continue;
			}
			// Entries stored under the bare key (before dismissals were kept per site) still count: tokens are random.
			$dismissed = $meta[ self::metaKey( (string) $key ) ] ?? ( $meta[ $key ] ?? null );
			if ( $dismissed === $notice['token'] ) {
				continue;
			}
			$out[ $key ] = $notice;
		}
		return $out;
	}

	/**
	 * admin_notices output for the current user.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 */
	public static function render( ProductDescriptor $d ): void {
		foreach ( self::visibleFor( $d, get_current_user_id() ) as $key => $notice ) {
			$url = wp_nonce_url(
				add_query_arg(
					array(
						'action' => $d->prefix . 'dismiss_notice',
						'notice' => $key,
					),
					admin_url( 'admin-post.php' )
				),
				$d->prefix . 'dismiss_notice'
			);
			printf(
				'<div class="notice notice-%1$s"><p>%2$s <a href="%3$s">%4$s</a></p></div>',
				esc_attr( (string) $notice['level'] ),
				esc_html( (string) $notice['message'] ),
				esc_url( $url ),
				esc_html__( 'Dismiss', 'catalogrelay' )
			);
		}
	}

	/**
	 * admin-post handler of the dismiss link.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 */
	public static function handleDismiss( ProductDescriptor $d ): void {
		$key = isset( $_REQUEST['notice'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified by EntryPointRegistry.
		self::dismiss( $d, get_current_user_id(), $key );
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url() );
		exit;
	}
}
