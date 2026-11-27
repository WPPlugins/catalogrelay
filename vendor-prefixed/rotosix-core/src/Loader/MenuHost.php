<?php
/**
 * Shared "Rotosix" parent menu.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Loader;

/**
 * Renders the parent menu and the submenus of every plugin in the won group.
 */
final class MenuHost {

	/**
	 * Hook admin_menu for a group.
	 *
	 * @param array $group Group from Negotiator.
	 * @return void
	 */
	public static function hook( array $group ): void {
		add_action(
			'admin_menu',
			static function () use ( $group ) {
				MenuHost::register( $group );
			}
		);
	}

	/**
	 * Register parent and submenu pages.
	 *
	 * @param array $group Group from Negotiator.
	 * @return bool Whether the parent menu was registered.
	 */
	public static function register( array $group ): bool {
		$cap = '';
		foreach ( $group['entries'] as $entry ) {
			foreach ( (array) $entry['menu_items'] as $item ) {
				if ( ! empty( $item['capability'] ) && current_user_can( $item['capability'] ) ) {
					$cap = $item['capability'];
					break 2;
				}
			}
		}
		if ( '' === $cap ) {
			return false;
		}
		$slug = $group['slug'];
		add_menu_page(
			'Rotosix',
			'Rotosix',
			$cap,
			$slug,
			static function () use ( $group ) {
				MenuHost::overview( $group );
			},
			'dashicons-admin-generic',
			58
		);
		$seen = array();
		foreach ( $group['entries'] as $entry ) {
			foreach ( (array) $entry['menu_items'] as $item ) {
				if ( empty( $item['slug'] ) || isset( $seen[ $item['slug'] ] ) || ! is_callable( $item['render'] ?? null ) ) {
					continue;
				}
				$seen[ $item['slug'] ] = true;
				$title                 = $item['title'] ?? $item['slug'];
				$title                 = ! is_string( $title ) && is_callable( $title ) ? (string) call_user_func( $title ) : (string) $title; // A string is literal even if it names a function.
				add_submenu_page( $slug, $title, $title, $item['capability'] ?? $cap, $item['slug'], $item['render'] );
			}
		}
		return true;
	}

	/**
	 * Parent page: list the plugins sharing the menu.
	 *
	 * @param array $group Group from Negotiator.
	 * @return void
	 */
	public static function overview( array $group ): void {
		echo '<div class="wrap"><h1>Rotosix</h1><ul>';
		foreach ( $group['entries'] as $entry ) {
			$first = $entry['menu_items'][0] ?? null;
			$label = esc_html( $entry['plugin_id'] ) . ' (' . esc_html( $entry['core_version'] ) . ')';
			if ( $first && ! empty( $first['slug'] ) ) {
				$label = '<a href="' . esc_url( admin_url( 'admin.php?page=' . rawurlencode( $first['slug'] ) ) ) . '">' . $label . '</a>';
			}
			echo '<li>' . $label . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		}
		echo '</ul></div>';
	}
}
