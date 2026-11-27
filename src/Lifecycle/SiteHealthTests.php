<?php
/**
 * Site Health tests (design 3).
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Lifecycle;

use Rotosix\CatalogRelay\Files\FileStore;

/**
 * Text conversion extensions, InnoDB (needed for atomic product creation) and the protection of the import directory.
 * Action Scheduler and WP-Cron are reported by the library's "CatalogRelay environment" test in the same group.
 */
final class SiteHealthTests {

	/**
	 * Tests for the shared Site Health group.
	 *
	 * @return array[]
	 */
	public static function tests(): array {
		return array(
			array(
				'id'       => 'engine',
				'label'    => static function () {
					return __( 'CatalogRelay import engine', 'catalogrelay' );
				},
				'callback' => array( self::class, 'engine' ),
			),
			array(
				'id'       => 'storage',
				'label'    => static function () {
					return __( 'CatalogRelay file storage', 'catalogrelay' );
				},
				'callback' => array( self::class, 'storage' ),
			),
		);
	}

	/**
	 * Extensions, InnoDB.
	 *
	 * @return array
	 */
	public static function engine(): array {
		global $wpdb;
		$problems = array();
		if ( ! function_exists( 'iconv' ) && ! function_exists( 'mb_convert_encoding' ) ) {
			$problems[] = __( 'Neither the iconv nor the mbstring PHP extension is installed: UTF-16 files are converted slowly.', 'catalogrelay' );
		}
		$engine = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $wpdb->posts ) );
		if ( 'innodb' !== strtolower( $engine ) ) {
			$problems[] = __( 'The products table is not InnoDB, so a product that is interrupted while it is created cannot be rolled back automatically. Rows without SKU are then failed instead of retried.', 'catalogrelay' );
		}
		return array(
			'label'       => $problems ? __( 'CatalogRelay needs attention', 'catalogrelay' ) : __( 'CatalogRelay can convert files and create products safely', 'catalogrelay' ),
			'status'      => $problems ? 'recommended' : 'good',
			'badge'       => array(
				'label' => 'CatalogRelay',
				'color' => 'blue',
			),
			'description' => '<p>' . implode( '</p><p>', array_map( 'esc_html', $problems ? $problems : array( __( 'Text conversion works and products are created atomically.', 'catalogrelay' ) ) ) ) . '</p>',
			'actions'     => '',
			'test'        => 'catalogrelay_engine',
		);
	}

	/**
	 * Import directory.
	 *
	 * @return array
	 */
	public static function storage(): array {
		$base    = FileStore::baseDir();
		$server  = isset( $_SERVER['SERVER_SOFTWARE'] ) ? strtolower( sanitize_text_field( wp_unslash( (string) $_SERVER['SERVER_SOFTWARE'] ) ) ) : '';
		$honours = false !== strpos( $server, 'apache' ) || false !== strpos( $server, 'litespeed' ) || false !== strpos( $server, 'iis' );
		if ( null === $base ) {
			return array(
				'label'       => __( 'The CatalogRelay import directory is not writable', 'catalogrelay' ),
				'status'      => 'critical',
				'badge'       => array(
					'label' => 'CatalogRelay',
					'color' => 'red',
				),
				'description' => '<p>' . esc_html__( 'The uploads directory cannot be written, so files cannot be imported.', 'catalogrelay' ) . '</p>',
				'actions'     => '',
				'test'        => 'catalogrelay_storage',
			);
		}
		return array(
			'label'       => $honours ? __( 'The CatalogRelay import directory has a deny rule', 'catalogrelay' ) : __( 'Protect the CatalogRelay import directory on your web server', 'catalogrelay' ),
			'status'      => $honours ? 'good' : 'recommended',
			'badge'       => array(
				'label' => 'CatalogRelay',
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html( $honours ? __( 'Uploaded files sit in a directory with a random name and a deny rule (.htaccess and web.config). The rule works where the web server reads these files; it is not tested from outside.', 'catalogrelay' ) : sprintf( /* translators: %s: directory */ __( 'Your web server may ignore .htaccess files. Add a rule that denies direct access to %s. The files already have random 128-bit names.', 'catalogrelay' ), $base ) ) . '</p>',
			'actions'     => '',
			'test'        => 'catalogrelay_storage',
		);
	}
}
