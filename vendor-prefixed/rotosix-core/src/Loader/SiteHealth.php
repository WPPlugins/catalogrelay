<?php
/**
 * Shared Site Health group.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Loader;

use Rotosix\CatalogRelay\Vendor\Core\Notify\HealthCheck;

/**
 * The election winner registers every plugin's tests exactly once.
 */
final class SiteHealth {

	/**
	 * Hook Site Health filters for a group.
	 *
	 * @param array $group Group from Negotiator.
	 * @return void
	 */
	public static function hook( array $group ): void {
		add_filter(
			'site_status_tests',
			static function ( $tests ) use ( $group ) {
				return SiteHealth::tests( (array) $tests, $group );
			}
		);
		add_filter(
			'debug_information',
			static function ( $info ) use ( $group ) {
				return SiteHealth::debugInfo( (array) $info, $group );
			}
		);
		foreach ( $group['entries'] as $entry ) {
			foreach ( (array) $entry['health_tests'] as $test ) {
				if ( ! empty( $test['async'] ) && ! empty( $test['id'] ) && is_callable( $test['callback'] ?? null ) ) {
					$id = 'rotosix_' . $entry['plugin_id'] . '_' . $test['id'];
					add_action(
						'wp_ajax_health-check-' . str_replace( '_', '-', $id ),
						static function () use ( $test, $id ) {
							check_ajax_referer( 'health-check-site-status' );
							if ( ! current_user_can( 'view_site_health_checks' ) ) {
								wp_send_json_error();
							}
							wp_send_json_success( HealthCheck::run( $test['callback'], $id ) );
						}
					);
				}
			}
		}
	}

	/**
	 * Add direct tests.
	 *
	 * @param array $tests Site Health tests.
	 * @param array $group Group.
	 * @return array
	 */
	public static function tests( array $tests, array $group ): array {
		foreach ( $group['entries'] as $entry ) {
			foreach ( (array) $entry['health_tests'] as $test ) {
				if ( empty( $test['id'] ) || ! is_callable( $test['callback'] ?? null ) ) {
					continue;
				}
				$label = $test['label'] ?? $test['id'];
				$label = ! is_string( $label ) && is_callable( $label ) ? (string) call_user_func( $label ) : (string) $label; // A string is literal even if it names a function.
				$id    = 'rotosix_' . $entry['plugin_id'] . '_' . $test['id'];
				if ( ! empty( $test['async'] ) ) {
					// Asynchronous test: WordPress calls the admin-ajax action health-check-<test> registered in hook().
					$tests['async'][ $id ] = array(
						'label'             => $label,
						'test'              => str_replace( '_', '-', $id ),
						'has_rest'          => false,
						'async_direct_test' => HealthCheck::wrap( $test['callback'], $id ),
					);
					continue;
				}
				$tests['direct'][ $id ] = array(
					'label' => $label,
					'test'  => HealthCheck::wrap( $test['callback'], $id ),
				);
			}
		}
		if ( ! empty( $group['multi_major'] ) && ! empty( $group['is_top'] ) ) {
			$tests['direct']['rotosix_core_major_conflict'] = array(
				'label' => 'Rotosix library versions',
				'test'  => array( __CLASS__, 'majorConflictResult' ),
			);
		}
		return $tests;
	}

	/**
	 * Non-fatal notice shown once when incompatible library majors coexist.
	 *
	 * @return array
	 */
	public static function majorConflictResult(): array {
		return array(
			'label'       => __( 'Multiple incompatible Rotosix library major versions detected', 'catalogrelay' ),
			'status'      => 'recommended',
			'badge'       => array(
				'label' => 'Rotosix',
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html__( 'Several plugins embed incompatible major versions of the Rotosix library. Each group works independently; updating all Rotosix plugins removes this notice.', 'catalogrelay' ) . '</p>',
			'actions'     => '',
			'test'        => 'rotosix_core_major_conflict',
		);
	}

	/**
	 * Add the "Rotosix" debug information section.
	 *
	 * @param array $info Debug info sections.
	 * @param array $group Group.
	 * @return array
	 */
	public static function debugInfo( array $info, array $group ): array {
		$fields = array();
		foreach ( $group['entries'] as $entry ) {
			$fields[ $entry['plugin_id'] ] = array(
				'label' => $entry['plugin_id'],
				'value' => $entry['core_version'],
			);
		}
		$info[ $group['slug'] ] = array(
			'label'  => 'Rotosix (' . $group['slug'] . ')',
			'fields' => $fields,
		);
		return $info;
	}
}
