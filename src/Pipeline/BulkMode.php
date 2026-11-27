<?php
/**
 * Bulk write mode (P09-FR-013, design 6.3).
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Pipeline;

/**
 * Entered by the rows of a chunk: term counting is deferred and cache invalidation is suspended while rows are written. The
 * deferred work is done in leave(), at the end of the chunk (the library's catalogrelay_core_job_chunk_end; an Action
 * Scheduler or WP-Cron worker goes on with other actions and events, which need WordPress' cache invalidation), at the end
 * of the job, and at shutdown (a chunk cut short by a fatal error).
 */
final class BulkMode {

	/**
	 * Whether active.
	 *
	 * @var bool
	 */
	private static $active = false;

	/**
	 * Whether leave() is registered for shutdown (once per process).
	 *
	 * @var bool
	 */
	private static $atShutdown = false;

	/**
	 * Hierarchical taxonomies whose tree changed while active.
	 *
	 * @var array<string,bool>
	 */
	private static $trees = array();

	/**
	 * Enter (idempotent).
	 *
	 * @return void
	 */
	public static function enter(): void {
		if ( self::$active ) {
			return;
		}
		self::$active = true;
		wp_defer_term_counting( true );
		wp_suspend_cache_invalidation( true );
		if ( ! self::$atShutdown ) {
			self::$atShutdown = true;
			register_shutdown_function( array( __CLASS__, 'leave' ) );
		}
	}

	/**
	 * Finish: term counts, parent sync, cache versions.
	 *
	 * @return void
	 */
	public static function leave(): void {
		Tx::abortOpen(); // A fatal error inside a create: nothing below may run inside its transaction.
		if ( ! self::$active ) {
			ParentSync::flush();
			return;
		}
		self::$active = false;
		// Invalidation first: the recount ends with clean_term_cache(), which does nothing while invalidation is suspended.
		wp_suspend_cache_invalidation( false );
		wp_defer_term_counting( false );
		// wp_insert_term() keeps a hierarchical taxonomy's children map (option "<taxonomy>_children") through
		// clean_term_cache(), which suspended invalidation skipped: a new child category was missing from its parent's
		// archive (include_children) until a category was edited.
		foreach ( array_keys( self::$trees ) as $taxonomy ) {
			clean_taxonomy_cache( $taxonomy );
		}
		self::$trees = array();
		ParentSync::flush();
		if ( function_exists( 'wp_cache_set_posts_last_changed' ) ) {
			wp_cache_set_posts_last_changed();
		}
		if ( function_exists( 'wp_cache_set_terms_last_changed' ) ) {
			wp_cache_set_terms_last_changed();
		}
		if ( class_exists( 'WC_Cache_Helper' ) ) {
			\WC_Cache_Helper::get_transient_version( 'product', true );
		}
		// WordPress defines wp_cache_flush_runtime() for every cache; an object cache without the feature makes it complain.
		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
	}

	/**
	 * A term with a parent was created in a hierarchical taxonomy while active: leave() rebuilds its children map.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return void
	 */
	public static function treeChanged( string $taxonomy ): void {
		if ( self::$active ) {
			self::$trees[ $taxonomy ] = true;
		}
	}

	/**
	 * Whether active (tests).
	 *
	 * @return bool
	 */
	public static function active(): bool {
		return self::$active;
	}
}
