<?php
/**
 * Controlled upload directory.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Lifecycle;

use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;

/**
 * A random-named directory below uploads with a deny rule and an empty index.php. When the web server does not
 * honour .htaccess (nginx, read-only filesystem) the result says so and the admin must add a rule by hand:
 * the library never pretends the directory is protected.
 */
final class ControlledDir {

	/**
	 * Ensure the directory exists.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return array {path: string|null, protected: bool, note: string}
	 */
	public static function ensure( ProductDescriptor $d ): array {
		$upload = wp_upload_dir( null, false );
		if ( ! empty( $upload['error'] ) ) {
			return array(
				'path'      => null,
				'protected' => false,
				'note'      => (string) $upload['error'],
			);
		}
		$option = $d->prefix . 'controlled_dir';
		$rel    = (string) get_option( $option, '' );
		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]+$/', $rel ) ) { // Missing, or a stored name that could leave uploads ("../").
			$rel = sanitize_key( $d->slug ) . '-' . wp_generate_password( 12, false, false );
		}
		$path = trailingslashit( $upload['basedir'] ) . $rel;
		if ( ! is_dir( $path ) && ! wp_mkdir_p( $path ) ) {
			return array(
				'path'      => null,
				'protected' => false,
				'note'      => __( 'The uploads directory is not writable.', 'catalogrelay' ),
			);
		}
		update_option( $option, $rel, false );
		// Plain PHP file functions are intentional: this runs without WP_Filesystem credentials.
		$index   = file_put_contents( $path . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$deny    = file_put_contents( $path . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$server  = isset( $_SERVER['SERVER_SOFTWARE'] ) ? strtolower( sanitize_text_field( wp_unslash( (string) $_SERVER['SERVER_SOFTWARE'] ) ) ) : '';
		$honours = false !== strpos( $server, 'apache' ) || false !== strpos( $server, 'litespeed' );
		if ( false === $index || false === $deny ) {
			/* translators: %s: directory path */
			$note = sprintf( __( 'The deny rule could not be written. Add a rule that denies direct access to %s.', 'catalogrelay' ), $path );
		} elseif ( ! $honours ) {
			/* translators: %s: directory path */
			$note = sprintf( __( 'Your web server may ignore .htaccess. Add a rule that denies direct access to %s.', 'catalogrelay' ), $path );
		} else {
			$note = '';
		}
		return array(
			'path'      => $path,
			'protected' => '' === $note,
			'note'      => $note,
		);
	}
}
