<?php
/**
 * Uninstall flow (CORE-FR-010).
 *
 * Self-contained by design: uninstall.php runs when the plugin is not loaded and the library autoloader does not
 * exist, so this file depends on nothing but WordPress and PHP. It takes a plain-array config (the same shape as
 * ProductDescriptor::uninstallConfig()).
 *
 * Config keys: id, prefix, log_table (default "log"), uninstall_default (keep|delete), uninstall_key (dot path),
 * non_interactive (optional bool; treated as true under WP-CLI),
 * uninstall: tables[], options_like[], meta{post[],term[],order[],order_item[]}, as_groups[], dirs_always[], dirs_on_delete[], cron[].
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Lifecycle;

/**
 * Removes one product's data without touching any other plugin that embeds the library.
 */
final class UninstallRunner {

	/**
	 * Library table suffixes (keep in sync with Modules::TABLES; a unit test enforces it).
	 */
	const LIB_TABLES = array( 'jobs', 'job_items', 'plans', 'plan_ops', 'ledger_batches', 'ledger' );

	/**
	 * Library cron hooks (without prefix; keep in sync with the modules' cronEvents(), an integration test enforces it).
	 * Cleared by name as well as by the prefix scan, for cron back ends whose events are not in the cron option.
	 */
	const LIB_CRON = array( 'core_log_cleanup', 'core_log_cleanup_continue', 'core_job_watchdog', 'core_job_cleanup', 'core_job_cleanup_continue', 'core_plan_cleanup', 'core_ledger_cleanup', 'core_ledger_cleanup_continue', 'core_webhook_retry' );

	/**
	 * Run the uninstall for the whole install (every site on multisite).
	 *
	 * @param array $cfg Config.
	 * @return array Report: sites[blog_id => status], errors[blog_id => message].
	 */
	public static function run( array $cfg ): array {
		$report = array(
			'sites'  => array(),
			'errors' => array(),
		);
		try {
			if ( is_multisite() ) {
				$ids = get_sites(
					array(
						'fields' => 'ids',
						'number' => 0,
					)
				);
				foreach ( $ids as $blog_id ) {
					switch_to_blog( (int) $blog_id );
					try {
						$report['sites'][ $blog_id ] = self::runSite( $cfg );
					} catch ( \Throwable $e ) {
						$report['errors'][ $blog_id ] = $e->getMessage();
					}
					restore_current_blog();
				}
				if ( $report['errors'] ) {
					update_site_option( $cfg['prefix'] . 'uninstall_report', $report );
				} elseif ( ! array_diff( $report['sites'], array( 'deleted' ) ) ) {
					self::safely( array( __CLASS__, 'deleteNetworkOptions' ), $cfg );
				}
			} else {
				$report['sites'][ get_current_blog_id() ] = self::runSite( $cfg );
			}
		} catch ( \Throwable $e ) {
			$report['errors']['fatal'] = $e->getMessage();
		}
		return $report;
	}

	/**
	 * Whether this site's stored setting asks for data deletion.
	 *
	 * @param array $cfg Config.
	 * @return bool
	 */
	public static function wantsDelete( array $cfg ): bool {
		$settings = get_option( $cfg['prefix'] . 'settings' );
		$key      = isset( $cfg['uninstall_key'] ) ? $cfg['uninstall_key'] : 'uninstall_delete';
		$default  = isset( $cfg['uninstall_default'] ) && 'delete' === $cfg['uninstall_default'];
		$value    = self::dotGet( is_array( $settings ) ? $settings : array(), $key, null );
		if ( null === $value ) {
			return $default;
		}
		return (bool) filter_var( $value, FILTER_VALIDATE_BOOLEAN );
	}

	/**
	 * Unrestored quarantine rows (also those a crash left mid-move: quarantining, releasing) plus rollbackable batches on
	 * the current site: unexpired open, committed or partly rolled back batches (a rollback can still be run or forced on
	 * them), and batches whose rollback is in progress (expiry and cleanup skip those).
	 *
	 * @param array $cfg Config.
	 * @return int
	 */
	public static function pendingItems( array $cfg ): int {
		global $wpdb;
		$ledger  = $wpdb->prefix . $cfg['prefix'] . 'ledger';
		$batches = $wpdb->prefix . $cfg['prefix'] . 'ledger_batches';
		$count   = 0;
		if ( self::tableExists( $ledger ) ) {
			$count += (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE state IN (%s, %s, %s)', $ledger, 'quarantined', 'quarantining', 'releasing' ) );
		}
		if ( self::tableExists( $batches ) ) {
			$count += (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE rollbackable = 1 AND ( ( status IN (%s, %s, %s) AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP()) ) OR status = %s )', $batches, 'open', 'committed', 'rolled_back_partial', 'rolling_back' ) );
		}
		return $count;
	}

	/**
	 * Whether a stored {prefix}uninstall_ack covers the given number of pending items (an acknowledgement of fewer
	 * items does not authorise deleting later ones).
	 *
	 * @param mixed $ack     Stored acknowledgement {items, at, user}.
	 * @param int   $pending Pending items now.
	 * @return bool
	 */
	public static function ackCovers( $ack, int $pending ): bool {
		return is_array( $ack ) && isset( $ack['items'] ) && (int) $ack['items'] >= $pending;
	}

	/**
	 * Uninstall one site (the current blog).
	 *
	 * @param array $cfg Config.
	 * @return string kept|kept_pending|deleted
	 */
	public static function runSite( array $cfg ): string {
		$un = isset( $cfg['uninstall'] ) && is_array( $cfg['uninstall'] ) ? $cfg['uninstall'] : array();

		if ( ! self::wantsDelete( $cfg ) ) {
			self::safely( array( __CLASS__, 'cancelActions' ), $cfg );
			self::safely( array( __CLASS__, 'clearCron' ), $cfg ); // Events are not data, and no callback is left to handle them.
			self::safely( array( __CLASS__, 'deleteDirs' ), isset( $un['dirs_always'] ) ? (array) $un['dirs_always'] : array() );
			return 'kept';
		}

		$pending = self::pendingItems( $cfg );
		if ( $pending > 0 ) {
			$acked = self::ackCovers( get_option( $cfg['prefix'] . 'uninstall_ack' ), $pending );
			if ( self::nonInteractive( $cfg ) || ! $acked ) {
				self::safely( array( __CLASS__, 'cancelActions' ), $cfg );
				self::safely( array( __CLASS__, 'clearCron' ), $cfg );
				self::safely( array( __CLASS__, 'deleteDirs' ), isset( $un['dirs_always'] ) ? (array) $un['dirs_always'] : array() );
				self::safely( array( __CLASS__, 'logKept' ), $cfg, $pending );
				return 'kept_pending';
			}
		}

		$ctrl = get_option( $cfg['prefix'] . 'controlled_dir' ); // Read before the options are deleted.
		self::cancelActions( $cfg );
		self::clearCron( $cfg );
		self::deleteTransientsAndOptions( $cfg );
		self::dropTables( $cfg );
		self::deleteMeta( $cfg );
		self::deleteUserMeta( $cfg );

		$dirs = array_merge( isset( $un['dirs_always'] ) ? (array) $un['dirs_always'] : array(), isset( $un['dirs_on_delete'] ) ? (array) $un['dirs_on_delete'] : array() );
		if ( is_string( $ctrl ) && '' !== $ctrl ) {
			$dirs[] = $ctrl;
		}
		self::deleteDirs( $dirs );
		foreach ( self::decisionOptions( $cfg ) as $name ) {
			delete_option( $name );
		}
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		return 'deleted';
	}

	/**
	 * WP-CLI uninstalls have nobody to confirm the data loss; "non_interactive" lets callers force the same behaviour.
	 *
	 * @param array $cfg Config.
	 * @return bool
	 */
	private static function nonInteractive( array $cfg ): bool {
		return ! empty( $cfg['non_interactive'] ) || ( defined( 'WP_CLI' ) && WP_CLI );
	}

	/**
	 * Cancel pending Action Scheduler actions of this product's groups.
	 *
	 * @param array $cfg Config.
	 * @return void
	 */
	public static function cancelActions( array $cfg ): void {
		global $wpdb;
		$groups = array( $cfg['prefix'] . 'jobs' );
		if ( ! empty( $cfg['uninstall']['as_groups'] ) ) {
			$groups = array_merge( $groups, (array) $cfg['uninstall']['as_groups'] );
		}
		if ( function_exists( 'as_unschedule_all_actions' ) && class_exists( 'ActionScheduler' ) && \ActionScheduler::is_initialized() ) {
			foreach ( $groups as $group ) {
				as_unschedule_all_actions( '', array(), $group );
			}
			return;
		}
		// Action Scheduler is missing: controlled DELETE on its tables (best effort).
		$actions = $wpdb->prefix . 'actionscheduler_actions';
		$grp     = $wpdb->prefix . 'actionscheduler_groups';
		if ( self::tableExists( $actions ) && self::tableExists( $grp ) ) {
			$placeholders = implode( ', ', array_fill( 0, count( $groups ), '%s' ) );
			$args         = array_merge( array( $actions, $grp, 'pending' ), $groups );
			$wpdb->query( $wpdb->prepare( "DELETE a FROM %i a INNER JOIN %i g ON a.group_id = g.group_id WHERE a.status = %s AND g.slug IN ($placeholders)", $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders generated from a list.
		}
	}

	/**
	 * Clear every cron event whose hook starts with the product prefix, plus declared extras.
	 *
	 * @param array $cfg Config.
	 * @return void
	 */
	private static function clearCron( array $cfg ): void {
		$prefix = $cfg['prefix'];
		$hooks  = array();
		foreach ( self::LIB_CRON as $suffix ) {
			$hooks[] = $prefix . $suffix;
		}
		if ( ! empty( $cfg['uninstall']['cron'] ) ) {
			$hooks = array_merge( $hooks, (array) $cfg['uninstall']['cron'] );
		}
		$cron = _get_cron_array();
		if ( is_array( $cron ) ) {
			foreach ( $cron as $events ) {
				foreach ( array_keys( (array) $events ) as $hook ) {
					if ( 0 === strpos( $hook, $prefix ) ) {
						$hooks[] = $hook;
					}
				}
			}
		}
		foreach ( array_unique( $hooks ) as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
	}

	/**
	 * Delete transients and options under the product prefix and declared option prefixes.
	 *
	 * @param array $cfg Config.
	 * @return void
	 */
	private static function deleteTransientsAndOptions( array $cfg ): void {
		global $wpdb;
		$prefixes = array_merge( array( $cfg['prefix'] ), isset( $cfg['uninstall']['options_like'] ) ? (array) $cfg['uninstall']['options_like'] : array() );
		foreach ( array( '_transient_', '_transient_timeout_' ) as $head ) {
			$prefixes[] = $head . $cfg['prefix'];
		}
		if ( ! is_multisite() ) {
			$prefixes[] = '_site_transient_' . $cfg['prefix'];
			$prefixes[] = '_site_transient_timeout_' . $cfg['prefix'];
		}
		$last = self::decisionOptions( $cfg );
		foreach ( $prefixes as $p ) {
			$names = $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( $p ) . '%' ) );
			foreach ( $names as $name ) {
				if ( in_array( $name, $last, true ) ) {
					continue; // Deleted at the end of runSite().
				}
				delete_option( $name ); // Through the API so object-cache copies are dropped too.
			}
		}
		if ( is_multisite() ) {
			// Network-wide transients live in sitemeta.
			foreach ( array( '_site_transient_', '_site_transient_timeout_' ) as $head ) {
				$names = $wpdb->get_col( $wpdb->prepare( 'SELECT meta_key FROM %i WHERE site_id = %d AND meta_key LIKE %s', $wpdb->sitemeta, get_current_network_id(), $wpdb->esc_like( $head . $cfg['prefix'] ) . '%' ) );
				foreach ( $names as $name ) {
					delete_site_option( $name );
				}
			}
		}
	}

	/**
	 * Network-level options under the product prefix (sitemeta, for example {prefix}settings_network), once every site
	 * deleted its data. {prefix}uninstall_report stays: it is the network's record of failed sites.
	 *
	 * @param array $cfg Config.
	 * @return void
	 */
	private static function deleteNetworkOptions( array $cfg ): void {
		global $wpdb;
		$names = $wpdb->get_col( $wpdb->prepare( 'SELECT meta_key FROM %i WHERE site_id = %d AND meta_key LIKE %s', $wpdb->sitemeta, get_current_network_id(), $wpdb->esc_like( $cfg['prefix'] ) . '%' ) );
		foreach ( $names as $name ) {
			if ( $cfg['prefix'] . 'uninstall_report' !== $name ) {
				delete_site_option( $name );
			}
		}
	}

	/**
	 * Options that decide what the uninstall does (the switch, the acknowledgement, the controlled directory). They are
	 * deleted after every other step, so a run that is killed half-way is retried with the same decision instead of
	 * falling back to the default.
	 *
	 * @param array $cfg Config.
	 * @return string[]
	 */
	private static function decisionOptions( array $cfg ): array {
		return array( $cfg['prefix'] . 'settings', $cfg['prefix'] . 'uninstall_ack', $cfg['prefix'] . 'controlled_dir' );
	}

	/**
	 * Drop the explicit table list: library tables plus declared product tables.
	 *
	 * @param array $cfg Config.
	 * @return void
	 */
	private static function dropTables( array $cfg ): void {
		global $wpdb;
		$suffixes = array_merge( array( isset( $cfg['log_table'] ) ? $cfg['log_table'] : 'log' ), self::LIB_TABLES, isset( $cfg['uninstall']['tables'] ) ? (array) $cfg['uninstall']['tables'] : array() );
		foreach ( array_unique( $suffixes ) as $suffix ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $cfg['prefix'] . $suffix ) );
		}
	}

	/**
	 * Delete declared meta keys. Order meta covers both HPOS and postmeta storage (architecture 6 exception); order item
	 * meta (e.g. shipping lines) lives in WooCommerce's order item meta table under both storages.
	 *
	 * @param array $cfg Config.
	 * @return void
	 */
	private static function deleteMeta( array $cfg ): void {
		global $wpdb;
		$meta = isset( $cfg['uninstall']['meta'] ) && is_array( $cfg['uninstall']['meta'] ) ? $cfg['uninstall']['meta'] : array();
		$map  = array(
			'post'       => array( $wpdb->postmeta ),
			'term'       => array( $wpdb->termmeta ),
			'order'      => array( $wpdb->postmeta, $wpdb->prefix . 'wc_orders_meta' ),
			'order_item' => array( $wpdb->prefix . 'woocommerce_order_itemmeta' ),
		);
		foreach ( $map as $kind => $tables ) {
			$keys = isset( $meta[ $kind ] ) ? array_values( (array) $meta[ $kind ] ) : array();
			if ( ! $keys ) {
				continue;
			}
			foreach ( $tables as $table ) {
				if ( ! self::tableExists( $table ) ) {
					continue;
				}
				foreach ( array_chunk( $keys, 50 ) as $chunk ) {
					$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%s' ) );
					$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE meta_key IN ($placeholders)", array_merge( array( $table ), $chunk ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders generated from a list.
				}
			}
		}
	}

	/**
	 * Delete user meta under the product prefix.
	 *
	 * @param array $cfg Config.
	 * @return void
	 */
	private static function deleteUserMeta( array $cfg ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key LIKE %s', $wpdb->usermeta, $wpdb->esc_like( $cfg['prefix'] ) . '%' ) );
	}

	/**
	 * Delete directories below the uploads base directory. Anything resolving outside uploads is ignored.
	 *
	 * @param array $relative Relative directory names.
	 * @return void
	 */
	public static function deleteDirs( array $relative ): void {
		$upload = wp_upload_dir( null, false );
		$base   = isset( $upload['basedir'] ) ? realpath( $upload['basedir'] ) : false;
		if ( false === $base ) {
			return;
		}
		foreach ( $relative as $rel ) {
			$rel = trim( (string) $rel, '/\\' );
			if ( '' === $rel || false !== strpos( $rel, '..' ) ) {
				continue;
			}
			$path = realpath( $base . '/' . $rel );
			if ( false === $path || 0 !== strpos( $path, $base . DIRECTORY_SEPARATOR ) ) {
				continue;
			}
			self::rrmdir( $path );
		}
	}

	/**
	 * Recursive delete (no WP_Filesystem: uninstall must not depend on credentials).
	 *
	 * @param string $path Directory.
	 * @return void
	 */
	private static function rrmdir( string $path ): void {
		$items = scandir( $path );
		if ( false === $items ) {
			return;
		}
		foreach ( $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$full = $path . DIRECTORY_SEPARATOR . $item;
			if ( is_dir( $full ) && ! is_link( $full ) ) {
				self::rrmdir( $full );
			} else {
				unlink( $full ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		rmdir( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir,WordPress.WP.AlternativeFunctions.rmdir_rmdir
	}

	/**
	 * Record, best effort, that data was kept because items are pending.
	 *
	 * @param array $cfg     Config.
	 * @param int   $pending Pending items.
	 * @return void
	 */
	private static function logKept( array $cfg, int $pending ): void {
		global $wpdb;
		$table = $wpdb->prefix . $cfg['prefix'] . ( isset( $cfg['log_table'] ) ? $cfg['log_table'] : 'log' );
		if ( ! self::tableExists( $table ) ) {
			return;
		}
		$wpdb->insert(
			$table,
			array(
				'ts_utc'      => gmdate( 'Y-m-d H:i:s' ),
				'level'       => 30,
				'actor_type'  => 'system',
				'object_type' => 'uninstall',
				'action'      => 'uninstall.kept_pending',
				'context'     => wp_json_encode( array( 'pending_items' => $pending ) ),
			)
		);
	}

	/**
	 * Call a step, never letting an exception escape.
	 *
	 * @param callable $callback Step.
	 * @param mixed    ...$args  Arguments.
	 * @return void
	 */
	private static function safely( callable $callback, ...$args ): void {
		try {
			call_user_func_array( $callback, $args );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Table existence (case-insensitive: with lower_case_table_names=1 the server reports a mixed-case prefix in lower case).
	 *
	 * @param string $table Full name.
	 * @return bool
	 */
	private static function tableExists( string $table ): bool {
		global $wpdb;
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return is_string( $found ) && 0 === strcasecmp( $table, $found );
	}

	/**
	 * Dot-path lookup (duplicated on purpose: this class must stand alone).
	 *
	 * @param array  $data    Data.
	 * @param string $path    Path.
	 * @param mixed  $default Fallback.
	 * @return mixed
	 */
	private static function dotGet( array $data, string $path, $default ) {
		if ( array_key_exists( $path, $data ) ) {
			return $data[ $path ];
		}
		$node = $data;
		foreach ( explode( '.', $path ) as $segment ) {
			if ( ! is_array( $node ) || ! array_key_exists( $segment, $node ) ) {
				return $default;
			}
			$node = $node[ $segment ];
		}
		return $node;
	}
}
