<?php
/**
 * Shared DDL for every core table.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Loader;

use Rotosix\CatalogRelay\Vendor\Core\Log\LogPolicy;

/**
 * Table definitions (design doc section 4). Part B builds on the jobs/plans/ledger tables defined here.
 *
 * Conventions for dbDelta: PRIMARY KEY followed by two spaces, one column per line, KEY (not INDEX),
 * string columns used in indexes are varchar(128) or shorter, no zero-date defaults, JSON stored as longtext.
 */
final class Schema {

	/**
	 * Revision of the library DDL. Bump when any table definition changes (additive only within a major version).
	 */
	const CORE_REV = 1;

	/**
	 * Full table name for a table suffix, e.g. wp_catalogrelay_jobs.
	 *
	 * @param ProductDescriptor $d      Product.
	 * @param string            $suffix Table suffix such as "jobs".
	 * @return string
	 */
	public static function table( ProductDescriptor $d, string $suffix ): string {
		global $wpdb;
		return $wpdb->prefix . $d->prefix . $suffix;
	}

	/**
	 * Suffixes of the library tables the product's declared modules own.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return string[]
	 */
	public static function suffixes( ProductDescriptor $d ): array {
		$out = array();
		foreach ( Modules::TABLES as $module => $suffixes ) {
			if ( ! $d->hasModule( $module ) ) {
				continue;
			}
			foreach ( $suffixes as $suffix ) {
				$out[] = ( 'log' === $suffix ) ? $d->logPolicy()->table : $suffix;
			}
		}
		return $out;
	}

	/**
	 * Whitelist of full table names for the declared modules.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return string[]
	 */
	public static function tableNames( ProductDescriptor $d ): array {
		$out = array();
		foreach ( self::suffixes( $d ) as $suffix ) {
			$out[] = self::table( $d, $suffix );
		}
		return $out;
	}

	/**
	 * Full names of the product's own tables (uninstall manifest "tables", created by its migration steps).
	 *
	 * @param ProductDescriptor $d Product.
	 * @return string[]
	 */
	public static function declaredTableNames( ProductDescriptor $d ): array {
		$out = array();
		foreach ( isset( $d->uninstall['tables'] ) ? (array) $d->uninstall['tables'] : array() as $suffix ) {
			$out[] = self::table( $d, (string) $suffix );
		}
		return $out;
	}

	/**
	 * CREATE TABLE statements for the declared modules, keyed by table suffix.
	 *
	 * @param ProductDescriptor $d       Product.
	 * @param string            $charset Output of $wpdb->get_charset_collate().
	 * @return array<string,string>
	 */
	public static function statements( ProductDescriptor $d, string $charset ): array {
		$out = array();
		foreach ( Modules::TABLES as $module => $suffixes ) {
			if ( ! $d->hasModule( $module ) ) {
				continue;
			}
			foreach ( $suffixes as $suffix ) {
				if ( 'log' === $suffix ) {
					$policy                = $d->logPolicy();
					$out[ $policy->table ] = self::log( self::table( $d, $policy->table ), $charset, $policy );
					continue;
				}
				$out[ $suffix ] = self::definition( $suffix, self::table( $d, $suffix ), $charset );
			}
		}
		return $out;
	}

	/**
	 * The log table, including per-product appended columns and the optional dedup key.
	 *
	 * @param string    $table   Full table name.
	 * @param string    $charset Charset/collate clause.
	 * @param LogPolicy $policy  Policy.
	 * @return string
	 */
	public static function log( string $table, string $charset, LogPolicy $policy ): string {
		$extra = '';
		foreach ( $policy->columns as $name => $ddl ) {
			$extra .= "  {$name} {$ddl},\n";
		}
		if ( $policy->dedup ) {
			$extra .= "  dedup_key char(32) NULL,\n";
		}
		$keys = "  PRIMARY KEY  (id),\n  KEY obj (object_type, object_id, id),\n  KEY level_id (level, id),\n  KEY ts (ts_utc),\n  KEY subject (subject_hash)";
		if ( $policy->dedup ) {
			$keys .= ",\n  UNIQUE KEY dedup_key (dedup_key)";
		}
		return "CREATE TABLE {$table} (\n" .
			"  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,\n" .
			"  ts_utc datetime NOT NULL,\n" .
			"  level tinyint(3) unsigned NOT NULL DEFAULT 20,\n" .
			"  actor_type varchar(8) NOT NULL DEFAULT 'system',\n" .
			"  actor_id bigint(20) unsigned NOT NULL DEFAULT 0,\n" .
			"  object_type varchar(40) NOT NULL DEFAULT '',\n" .
			"  object_id varchar(64) NOT NULL DEFAULT '',\n" .
			"  action varchar(64) NOT NULL,\n" .
			"  job_id bigint(20) unsigned NULL,\n" .
			"  subject_hash char(40) NULL,\n" .
			"  context longtext NULL,\n" .
			$extra .
			$keys . "\n) {$charset}";
	}

	/**
	 * Names of the base log columns (appended columns may not reuse them).
	 *
	 * @return string[]
	 */
	public static function logBaseColumns(): array {
		return array( 'id', 'ts_utc', 'level', 'actor_type', 'actor_id', 'object_type', 'object_id', 'action', 'job_id', 'subject_hash', 'context', 'dedup_key' );
	}

	/**
	 * DDL for a non-log table.
	 *
	 * @param string $suffix  Table suffix.
	 * @param string $table   Full table name.
	 * @param string $charset Charset/collate clause.
	 * @return string
	 */
	public static function definition( string $suffix, string $table, string $charset ): string {
		switch ( $suffix ) {
			case 'jobs':
				return "CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  job_type varchar(64) NOT NULL,
  status varchar(24) NOT NULL DEFAULT 'queued',
  control varchar(8) NOT NULL DEFAULT '',
  exclusive_group varchar(64) NOT NULL DEFAULT '',
  queue_seq bigint(20) unsigned NOT NULL DEFAULT 0,
  params_json longtext NULL,
  cursor_json longtext NULL,
  cursor_version smallint(5) unsigned NOT NULL DEFAULT 1,
  total bigint(20) unsigned NULL,
  processed bigint(20) unsigned NOT NULL DEFAULT 0,
  failed bigint(20) unsigned NOT NULL DEFAULT 0,
  skipped bigint(20) unsigned NOT NULL DEFAULT 0,
  lock_owner varchar(64) NULL,
  lock_expires bigint(20) unsigned NOT NULL DEFAULT 0,
  lease_seq bigint(20) unsigned NOT NULL DEFAULT 0,
  heartbeat_at bigint(20) unsigned NOT NULL DEFAULT 0,
  strike_key varchar(128) NULL,
  strike_count tinyint(3) unsigned NOT NULL DEFAULT 0,
  stats_json text NULL,
  last_error text NULL,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NULL,
  started_at datetime NULL,
  finished_at datetime NULL,
  PRIMARY KEY  (id),
  KEY grp_status (exclusive_group, status, queue_seq),
  KEY status_lock (status, lock_expires),
  KEY type_status (job_type, status)
) {$charset}";
			case 'job_items':
				return "CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  job_id bigint(20) unsigned NOT NULL,
  item_key varchar(128) NOT NULL,
  status varchar(12) NOT NULL DEFAULT 'started',
  attempt tinyint(3) unsigned NOT NULL DEFAULT 1,
  crash_count tinyint(3) unsigned NOT NULL DEFAULT 0,
  next_retry_at bigint(20) unsigned NOT NULL DEFAULT 0,
  payload_json text NULL,
  result_ref varchar(128) NULL,
  error_code varchar(40) NULL,
  error_msg varchar(500) NULL,
  updated_at datetime NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY job_item (job_id, item_key),
  KEY job_status (job_id, status, next_retry_at)
) {$charset}";
			case 'plans':
				return "CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  plan_type varchar(64) NOT NULL,
  mode varchar(10) NOT NULL DEFAULT 'executable',
  status varchar(12) NOT NULL DEFAULT 'building',
  content_hash char(64) NULL,
  chain_state char(64) NULL,
  op_count bigint(20) unsigned NOT NULL DEFAULT 0,
  size_bytes bigint(20) unsigned NOT NULL DEFAULT 0,
  summary_json longtext NULL,
  meta_json longtext NULL,
  build_job_id bigint(20) unsigned NULL,
  exec_job_id bigint(20) unsigned NULL,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NULL,
  expires_at datetime NULL,
  PRIMARY KEY  (id),
  KEY status_exp (status, expires_at),
  KEY type_id (plan_type, id)
) {$charset}";
			case 'plan_ops':
				return "CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  plan_id bigint(20) unsigned NOT NULL,
  seq int(10) unsigned NOT NULL,
  op_key varchar(128) NOT NULL,
  op_type varchar(40) NOT NULL,
  adapter varchar(40) NOT NULL DEFAULT '',
  object_ref varchar(128) NOT NULL,
  changes_json longtext NOT NULL,
  risk_level tinyint(3) unsigned NOT NULL DEFAULT 0,
  risk_tags varchar(190) NOT NULL DEFAULT '',
  pre_fp char(64) NOT NULL DEFAULT '',
  op_hash char(64) NOT NULL,
  exec_status varchar(16) NOT NULL DEFAULT 'pending',
  exec_msg varchar(255) NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY plan_seq (plan_id, seq),
  UNIQUE KEY plan_opkey (plan_id, op_key),
  KEY plan_exec (plan_id, exec_status, seq)
) {$charset}";
			case 'ledger_batches':
				return "CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  batch_type varchar(64) NOT NULL,
  label varchar(190) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'open',
  rollbackable tinyint(1) NOT NULL DEFAULT 1,
  snapshots tinyint(1) NOT NULL DEFAULT 1,
  plan_id bigint(20) unsigned NULL,
  job_id bigint(20) unsigned NULL,
  rollback_job_id bigint(20) unsigned NULL,
  object_count int(10) unsigned NOT NULL DEFAULT 0,
  snapshot_bytes bigint(20) unsigned NOT NULL DEFAULT 0,
  summary_json longtext NULL,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NULL,
  expires_at datetime NULL,
  PRIMARY KEY  (id),
  KEY status_exp (status, expires_at),
  KEY job (job_id),
  KEY plan (plan_id)
) {$charset}";
			case 'ledger':
				return "CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  batch_id bigint(20) unsigned NOT NULL,
  adapter varchar(40) NOT NULL,
  object_ref varchar(128) NOT NULL,
  state varchar(16) NOT NULL DEFAULT 'captured',
  snapshot longtext NULL,
  snap_enc tinyint(1) NOT NULL DEFAULT 0,
  snapshot_fp char(64) NOT NULL DEFAULT '',
  post_fp char(64) NULL,
  quarantine_until datetime NULL,
  subject_hash char(40) NULL,
  snap_bytes int(10) unsigned NOT NULL DEFAULT 0,
  updated_at datetime NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY batch_obj (batch_id, adapter, object_ref),
  KEY obj (adapter, object_ref, id),
  KEY batch_state (batch_id, state, id),
  KEY quarantine (state, quarantine_until),
  KEY subject (subject_hash)
) {$charset}";
		}
		throw new \Rotosix\CatalogRelay\Vendor\Core\Exception\InvalidArgument( sprintf( 'Unknown core table "%s".', $suffix ) );
	}
}
