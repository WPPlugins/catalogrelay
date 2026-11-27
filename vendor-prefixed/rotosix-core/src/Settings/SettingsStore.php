<?php
/**
 * Settings persistence.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Settings;

use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;

/**
 * Reads and writes the {prefix}settings option (site-level) and {prefix}settings_network (network-level fields).
 */
final class SettingsStore {

	/**
	 * Flattened field declarations keyed by field id; each gets a "group" key.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return array<string,array>
	 */
	public static function fields( ProductDescriptor $d ): array {
		$out = array();
		foreach ( (array) ( $d->settings['groups'] ?? array() ) as $group ) {
			foreach ( (array) ( $group['fields'] ?? array() ) as $field ) {
				if ( empty( $field['id'] ) ) {
					continue;
				}
				$field['group']      = $group['id'] ?? '';
				$out[ $field['id'] ] = $field;
			}
		}
		return $out;
	}

	/**
	 * Current settings schema version.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return int
	 */
	public static function schema( ProductDescriptor $d ): int {
		return max( 1, (int) ( $d->settings['schema'] ?? 1 ) );
	}

	/**
	 * Defaults for every declared field.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return array
	 */
	public static function defaults( ProductDescriptor $d ): array {
		$out = array();
		foreach ( self::fields( $d ) as $id => $field ) {
			if ( array_key_exists( 'default', $field ) ) {
				$out = Dot::set( $out, $id, $field['default'] );
			}
		}
		return $out;
	}

	/**
	 * Whether any value has ever been saved.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return bool
	 */
	public static function hasSaved( ProductDescriptor $d ): bool {
		$v = get_option( $d->settingsOption() );
		return is_array( $v ) && $v;
	}

	/**
	 * Run the declared settings migrations ($d->settings['migrations'][from] => callable( array ): array) on a tree
	 * written under an older settings schema.
	 *
	 * @param ProductDescriptor $d    Product.
	 * @param array             $tree Settings tree.
	 * @param int               $from Schema the tree was written with.
	 * @return array
	 */
	public static function migrate( ProductDescriptor $d, array $tree, int $from ): array {
		$current = self::schema( $d );
		for ( $v = max( 1, $from ); $v < $current; $v++ ) {
			$migrate = $d->settings['migrations'][ $v ] ?? null;
			if ( is_callable( $migrate ) ) {
				$tree = (array) call_user_func( $migrate, $tree );
			}
		}
		return $tree;
	}

	/**
	 * The stored per-site tree, migrated to the current settings schema when it was written by an older one (the
	 * migrated tree is persisted by the next save, which stamps the current schema).
	 *
	 * @param ProductDescriptor $d Product.
	 * @return array
	 */
	public static function stored( ProductDescriptor $d ): array {
		$saved = get_option( $d->settingsOption() );
		if ( ! is_array( $saved ) ) {
			return array();
		}
		$from = isset( $saved['v'] ) && is_numeric( $saved['v'] ) ? (int) $saved['v'] : 1;
		return $from < self::schema( $d ) ? self::migrate( $d, $saved, $from ) : $saved;
	}

	/**
	 * Saved + default values merged (network-level fields from the site option).
	 *
	 * @param ProductDescriptor $d Product.
	 * @return array
	 */
	public static function values( ProductDescriptor $d ): array {
		$out = array_replace_recursive( self::defaults( $d ), self::stored( $d ) );
		$net = get_site_option( $d->settingsOption() . '_network' );
		if ( is_array( $net ) ) {
			foreach ( self::fields( $d ) as $id => $field ) {
				if ( ! empty( $field['network'] ) && Dot::has( $net, $id ) ) {
					$out = Dot::set( $out, $id, Dot::get( $net, $id ) );
				}
			}
		}
		return $out;
	}

	/**
	 * Read one value.
	 *
	 * @param ProductDescriptor $d       Product.
	 * @param string            $path    Dot path.
	 * @param mixed             $default Fallback.
	 * @return mixed
	 */
	public static function get( ProductDescriptor $d, string $path, $default = null ) {
		return Dot::get( self::values( $d ), $path, $default );
	}

	/**
	 * Persist values: the per-site option first, then the network fields to the site option (one write each).
	 *
	 * @param ProductDescriptor $d      Product.
	 * @param array             $values Complete new value tree.
	 * @return bool Whether both options now hold the new values (false: a write failed or a filter refused it).
	 */
	public static function save( ProductDescriptor $d, array $values ): bool {
		$site = $values;
		$net  = array();
		foreach ( self::fields( $d ) as $id => $field ) {
			if ( ! empty( $field['network'] ) && Dot::has( $values, $id ) ) {
				$net = Dot::set( $net, $id, Dot::get( $values, $id ) );
			}
		}
		foreach ( self::fields( $d ) as $id => $field ) {
			if ( ! empty( $field['network'] ) ) {
				$site = Dot::unset( $site, $id );
			}
		}
		$site['v'] = self::schema( $d );
		// update_option() also returns false when nothing changed, so success is checked by reading the value back.
		update_option( $d->settingsOption(), $site, ! empty( $d->settings['autoload'] ) );
		$ok = get_option( $d->settingsOption() ) === $site;
		if ( $ok && $net ) {
			update_site_option( $d->settingsOption() . '_network', $net );
			$ok = get_site_option( $d->settingsOption() . '_network' ) === $net;
		}
		return $ok;
	}

	/**
	 * Apply validated values (by field id) to a value tree.
	 *
	 * @param array $tree  Value tree.
	 * @param array $clean Validated values keyed by field id.
	 * @return array
	 */
	public static function apply( array $tree, array $clean ): array {
		foreach ( $clean as $id => $value ) {
			$tree = Dot::set( $tree, (string) $id, $value );
		}
		return $tree;
	}

	/**
	 * Messages of the "impact" callbacks of the fields whose value changes (AC-002-5), keyed by field id.
	 *
	 * @param array $fields Field declarations keyed by id.
	 * @param array $before Current values.
	 * @param array $after  Values after the change.
	 * @return array<string,string>
	 */
	public static function impacts( array $fields, array $before, array $after ): array {
		$out = array();
		foreach ( $fields as $id => $field ) {
			$old = Dot::get( $before, (string) $id );
			$new = Dot::get( $after, (string) $id );
			if ( $old === $new || ! isset( $field['impact'] ) || ! is_callable( $field['impact'] ) ) {
				continue;
			}
			$message = call_user_func( $field['impact'], $new, $old, $after );
			if ( is_string( $message ) && '' !== $message ) {
				$out[ $id ] = $message;
			}
		}
		return $out;
	}

	/**
	 * Persist a value tree the way the settings form and the import do: the effective value of every field in scope
	 * that the current user may edit is written over the stored tree (other stored keys, e.g. a product's state, keep
	 * their stored value).
	 *
	 * @param ProductDescriptor $d      Product.
	 * @param array             $all    Full value tree (defaults + saved + changes).
	 * @param array|null        $fields Fields in scope keyed by id (null: all declared fields).
	 * @return bool See save().
	 */
	public static function persist( ProductDescriptor $d, array $all, ?array $fields = null ): bool {
		$tree = self::stored( $d );
		foreach ( null === $fields ? self::fields( $d ) : $fields as $id => $field ) {
			if ( self::canEdit( $field ) && Dot::has( $all, $id ) ) {
				$tree = Dot::set( $tree, $id, Dot::get( $all, $id ) );
			}
		}
		return self::save( $d, $tree );
	}

	/**
	 * Whether the current user may edit a field.
	 *
	 * @param array $field Field.
	 * @return bool
	 */
	public static function canEdit( array $field ): bool {
		if ( ! empty( $field['network'] ) && ! is_super_admin() ) {
			return false;
		}
		return empty( $field['capability'] ) || current_user_can( $field['capability'] );
	}
}
