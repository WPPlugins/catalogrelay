<?php
/**
 * Rotosix shared cross-plugin hook contract (architecture doc section 4).
 *
 * This is the ONLY place the four shared hook names are defined. The file is
 * excluded from namespace rewriting when the core is vendored into a plugin
 * and is safe to include multiple times (every constant is guarded).
 *
 * Contract (no other cross-plugin hooks may be added):
 *
 * ROTOSIX_HOOK_REGISTRY
 *   filter, array. Each plugin appends
 *   {schema:1, plugin_id, core_version, menu_items[], health_tests[]} at
 *   plugins_loaded priority 1. The plugin with the highest core version
 *   renders the shared "Rotosix" parent menu and Site Health group at init.
 *
 * ROTOSIX_HOOK_ALLOW_OUTBOUND
 *   filter, bool. apply_filters( HOOK, true, array $context ) with context
 *   {channel, product, alert_key, exempt}. Returning false means the core only
 *   logs and never queues a retry. Provider: SafeStep (when armed).
 *
 * ROTOSIX_HOOK_MAINTENANCE_HOOKS
 *   filter, string[]. Plugins register their WP-Cron maintenance hook names so
 *   SafeStep can allow-list them while neutralising scheduled tasks.
 *
 * ROTOSIX_HOOK_ENV_STATE
 *   filter, array|null. SafeStep exposes {state: unconfirmed|armed|production,
 *   since}; default null when SafeStep is not active. Consumer: CatalogRelay.
 *
 * @package Rotosix\Core
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals

if ( ! defined( 'ROTOSIX_HOOK_REGISTRY' ) ) {
	define( 'ROTOSIX_HOOK_REGISTRY', 'rotosix_core_registry' );
}

if ( ! defined( 'ROTOSIX_HOOK_ALLOW_OUTBOUND' ) ) {
	define( 'ROTOSIX_HOOK_ALLOW_OUTBOUND', 'rotosix_core_allow_outbound' );
}

if ( ! defined( 'ROTOSIX_HOOK_MAINTENANCE_HOOKS' ) ) {
	define( 'ROTOSIX_HOOK_MAINTENANCE_HOOKS', 'rotosix_core_maintenance_hooks' );
}

if ( ! defined( 'ROTOSIX_HOOK_ENV_STATE' ) ) {
	define( 'ROTOSIX_HOOK_ENV_STATE', 'rotosix_env_state' );
}
