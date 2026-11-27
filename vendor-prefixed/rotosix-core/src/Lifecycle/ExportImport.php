<?php
/**
 * Settings export and import (CORE-FR-010).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Lifecycle;

use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;
use Rotosix\CatalogRelay\Vendor\Core\Settings\Dot;
use Rotosix\CatalogRelay\Vendor\Core\Settings\SettingsStore;
use Rotosix\CatalogRelay\Vendor\Core\Settings\Validator;

/**
 * JSON export with a schema version; import migrates older schemas, rejects newer ones, and writes nothing unless
 * every field validates. Secret fields, network-level fields and the uninstall switch are never exported or imported,
 * nor are fields whose own capability the current user lacks.
 */
final class ExportImport {

	/**
	 * Fields that take part in export/import.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return array<string,array>
	 */
	private static function portable( ProductDescriptor $d ): array {
		$out = array();
		foreach ( SettingsStore::fields( $d ) as $id => $field ) {
			if ( ! empty( $field['secret'] ) || ! empty( $field['network'] ) || $id === $d->uninstallKey ) {
				continue;
			}
			$out[ $id ] = $field;
		}
		return $out;
	}

	/**
	 * Build the export document.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return array
	 */
	public static function export( ProductDescriptor $d ): array {
		$values   = SettingsStore::values( $d );
		$settings = array();
		foreach ( self::portable( $d ) as $id => $field ) {
			if ( SettingsStore::canEdit( $field ) && Dot::has( $values, $id ) ) {
				$settings = Dot::set( $settings, $id, Dot::get( $values, $id ) );
			}
		}
		return array(
			'plugin'      => $d->id,
			'schema'      => SettingsStore::schema( $d ),
			'exported_at' => gmdate( 'c' ),
			'settings'    => $settings,
		);
	}

	/**
	 * Import a JSON document.
	 *
	 * @param ProductDescriptor $d    Product.
	 * @param string            $json JSON text.
	 * @return array {ok: bool, code: imported|invalid_file|wrong_plugin|schema_too_new|invalid_values|needs_confirmation|save_failed,
	 *               message: string, errors: array<string,string> (per field id; the impact messages for needs_confirmation)}
	 */
	public static function import( ProductDescriptor $d, string $json ): array {
		$fail = static function ( $code, $message, $errors = array() ) {
			return array(
				'ok'      => false,
				'code'    => $code,
				'message' => $message,
				'errors'  => $errors,
			);
		};
		$doc  = json_decode( $json, true );
		// Schemas start at 1 (SettingsStore::schema()); a lower value would also drive the migration loop below.
		if ( ! is_array( $doc ) || ! isset( $doc['schema'], $doc['settings'] ) || ! is_array( $doc['settings'] ) || ! is_int( $doc['schema'] ) || $doc['schema'] < 1 ) {
			return $fail( 'invalid_file', __( 'This is not a valid settings export.', 'catalogrelay' ) );
		}
		if ( isset( $doc['plugin'] ) && $doc['plugin'] !== $d->id ) {
			return $fail( 'wrong_plugin', __( 'This export belongs to a different plugin.', 'catalogrelay' ) );
		}
		$current = SettingsStore::schema( $d );
		if ( $doc['schema'] > $current ) {
			return $fail( 'schema_too_new', __( 'This export was created by a newer version. Please update the plugin and try again.', 'catalogrelay' ) );
		}
		$settings = SettingsStore::migrate( $d, $doc['settings'], $doc['schema'] );
		$portable = self::portable( $d );
		$errors   = array();
		$submit   = array();
		foreach ( self::flatten( $settings ) as $id => $raw ) {
			if ( $id === $d->uninstallKey ) {
				continue;
			}
			if ( ! isset( $portable[ $id ] ) ) {
				$errors[ $id ] = __( 'Unknown setting.', 'catalogrelay' );
				continue;
			}
			if ( ! SettingsStore::canEdit( $portable[ $id ] ) ) {
				continue; // Like the uninstall switch: a field this user may not edit keeps its value.
			}
			$submit[ $id ] = $raw;
		}
		// Cross-field validators see the values this import would produce, as on the settings form.
		$before                  = SettingsStore::values( $d );
		list( $clean, $invalid ) = Validator::validateAll( $portable, $submit, $before );
		$errors                 += $invalid;
		if ( $errors ) {
			return $fail( 'invalid_values', __( 'Some settings are invalid. Nothing was imported.', 'catalogrelay' ), $errors );
		}
		// Changes whose impact the settings form would ask to confirm (AC-002-5) are not applied by an import.
		$after   = SettingsStore::apply( $before, $clean );
		$impacts = SettingsStore::impacts( $portable, $before, $after );
		if ( $impacts ) {
			return $fail( 'needs_confirmation', __( 'Nothing was imported: some changes need your confirmation. Make them in the settings form first, then import the file again.', 'catalogrelay' ), $impacts );
		}
		// Persisted like a save of the settings form, over the fields an import may write.
		if ( ! SettingsStore::persist( $d, $after, $portable ) ) {
			return $fail( 'save_failed', __( 'The settings could not be saved. Please try again.', 'catalogrelay' ) );
		}
		return array(
			'ok'      => true,
			'code'    => 'imported',
			'message' => __( 'Settings imported.', 'catalogrelay' ),
			'errors'  => array(),
		);
	}

	/**
	 * Flatten a nested tree into dot paths, stopping at declared leaf paths is not possible without the schema, so
	 * scalar leaves and lists are leaves; associative arrays are descended into.
	 *
	 * @param array  $tree   Tree.
	 * @param string $prefix Path prefix.
	 * @return array<string,mixed>
	 */
	private static function flatten( array $tree, string $prefix = '' ): array {
		$out = array();
		foreach ( $tree as $key => $value ) {
			$path = '' === $prefix ? (string) $key : $prefix . '.' . $key;
			if ( is_array( $value ) && $value && array_keys( $value ) !== range( 0, count( $value ) - 1 ) ) {
				$out += self::flatten( $value, $path );
			} else {
				$out[ $path ] = $value;
			}
		}
		return $out;
	}

	/**
	 * Admin-post: download the export.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 */
	public static function downloadEntry( ProductDescriptor $d ): void {
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $d->id . '-settings.json' ) . '"' );
		echo wp_json_encode( self::export( $d ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON download.
		exit;
	}

	/**
	 * Admin-post: import an uploaded file.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 */
	public static function uploadEntry( ProductDescriptor $d ): void {
		$json = '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified by EntryPointRegistry; the file is only parsed as JSON.
		$tmp = isset( $_FILES['settings_file']['tmp_name'] ) ? (string) $_FILES['settings_file']['tmp_name'] : '';
		if ( '' !== $tmp && is_uploaded_file( $tmp ) ) {
			$json = (string) file_get_contents( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local temp upload.
		}
		$result = self::import( $d, $json );
		set_transient( self::resultKey( $d ), $result, MINUTE_IN_SECONDS ); // Shown once by the settings page.
		wp_safe_redirect( add_query_arg( 'rotosix_import', $result['ok'] ? 'ok' : $result['code'], admin_url( 'admin.php?page=' . $d->slug ) ) );
		exit;
	}

	/**
	 * Transient that hands the current user's last import result to the settings page.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return string
	 */
	public static function resultKey( ProductDescriptor $d ): string {
		return $d->prefix . 'import_result_' . get_current_user_id();
	}
}
