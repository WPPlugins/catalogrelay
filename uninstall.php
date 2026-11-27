<?php
/**
 * Uninstall: import files and pending Action Scheduler actions are always removed; tables, options and product meta are
 * removed unless the setting "Keep data when the plugin is deleted" is on (P09-NFR-011).
 *
 * @package Rotosix\CatalogRelay
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/vendor-prefixed/rotosix-core/src/Lifecycle/UninstallRunner.php';

\Rotosix\CatalogRelay\Vendor\Core\Lifecycle\UninstallRunner::run(
	array(
		'id'                => 'catalogrelay',
		'prefix'            => 'catalogrelay_',
		'modules'           => array( 'settings', 'log', 'jobs', 'plans', 'ledger', 'notify', 'compat', 'lifecycle' ),
		'log_table'         => 'log',
		'uninstall_default' => 'delete',
		'uninstall_key'     => 'uninstall_delete',
		'uninstall'         => array(
			'tables'         => array( 'job_rows' ),
			'options_like'   => array( 'catalogrelay_' ),
			'meta'           => array(
				'post' => array( '_catalogrelay_row_key', '_catalogrelay_source', '_catalogrelay_url_sha1', '_catalogrelay_stock_applied' ),
			),
			'cron'           => array( 'catalogrelay_cleanup', 'catalogrelay_cleanup_continue' ),
			'as_groups'      => array( 'catalogrelay', 'catalogrelay_jobs' ),
			'dirs_always'    => array( 'catalogrelay' ),
			'dirs_on_delete' => array(),
		),
	)
);
