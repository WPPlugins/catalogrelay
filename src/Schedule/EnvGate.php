<?php
/**
 * Environment gate for scheduled imports (P09-FR-017 AC3, change record v1.1).
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Schedule;

/**
 * Scheduled imports run only on a production site. The answer comes from the shared contract filter rotosix_env_state
 * (published by SafeStep Staging Guard: state unconfirmed, armed or production); without that plugin the filter returns
 * null and WordPress' own wp_get_environment_type() decides. A guard that has not been told the site is production
 * ("unconfirmed") or that protects it ("armed") pauses the schedule too: a copied site must not pull supplier feeds.
 * Manual imports are never affected.
 */
final class EnvGate {

	/**
	 * Verdict.
	 *
	 * @return array {allowed: bool, state: string, source: string}
	 */
	public static function check(): array {
		$state = apply_filters( ROTOSIX_HOOK_ENV_STATE, null );
		if ( is_array( $state ) ) {
			$s = isset( $state['state'] ) ? (string) $state['state'] : '';
			return array(
				'allowed' => 'production' === $s,
				'state'   => $s,
				'source'  => 'rotosix_env_state',
			);
		}
		/**
		 * Filters the environment type used when no staging guard publishes rotosix_env_state.
		 *
		 * @param string $env Value of wp_get_environment_type().
		 */
		$env = (string) apply_filters( 'catalogrelay_environment_type', wp_get_environment_type() );
		return array(
			'allowed' => 'production' === $env,
			'state'   => $env,
			'source'  => 'wp_environment_type',
		);
	}

	/**
	 * Whether scheduled imports may run now.
	 *
	 * @return bool
	 */
	public static function allows(): bool {
		return (bool) self::check()['allowed'];
	}
}
