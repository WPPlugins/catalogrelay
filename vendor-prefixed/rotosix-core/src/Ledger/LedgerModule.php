<?php
/**
 * Ledger module (CORE-FR-005).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Ledger;

use Rotosix\CatalogRelay\Vendor\Core\Exception\BatchBusy;
use Rotosix\CatalogRelay\Vendor\Core\Exception\BatchNotRollbackable;
use Rotosix\CatalogRelay\Vendor\Core\Exception\JobsUnavailable;
use Rotosix\CatalogRelay\Vendor\Core\Exception\RollbackRejected;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\JobRegistry;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\Watchdog;
use Rotosix\CatalogRelay\Vendor\Core\Loader\EntryPointRegistry;
use Rotosix\CatalogRelay\Vendor\Core\Loader\ModuleInterface;
use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;
use Rotosix\CatalogRelay\Vendor\Core\Loader\RequestContext;

/**
 * Registers the rollback job type, the built-in "option" and "postmeta" adapters, the rollback/force-restore entry points
 * and the daily cleanup.
 */
final class LedgerModule implements ModuleInterface {

	/**
	 * Module id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'ledger';
	}

	/**
	 * Register types and adapters (always) and hooks for the request context.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 */
	public function boot( ProductDescriptor $d ): void {
		JobRegistry::register( $d, new RollbackJob( $d ) );
		AdapterRegistry::registerFor( $d, new OptionAdapter() );
		AdapterRegistry::registerFor( $d, new PostMetaAdapter() );
		$is_cli = defined( 'WP_CLI' ) && WP_CLI;
		if ( RequestContext::cronMayRun() || is_admin() || $is_cli ) {
			add_action(
				LedgerCleanup::hook( $d ),
				static function () use ( $d ) {
					LedgerCleanup::run( $d );
				}
			);
			add_action(
				LedgerCleanup::continueHook( $d ),
				static function () use ( $d ) {
					LedgerCleanup::run( $d );
				}
			);
			// The jobs watchdog tick also finishes rollbacks whose job ended without setting the batch status.
			add_action(
				Watchdog::hook( $d ),
				static function () use ( $d ) {
					( new LedgerService( $d ) )->finishStuckRollbacks();
				}
			);
		}
		if ( is_admin() || $is_cli ) {
			EntryPointRegistry::add(
				array(
					'type'         => 'admin_post',
					'name'         => $d->prefix . 'ledger_rollback',
					'capability'   => $d->capability,
					'nonce_action' => $d->prefix . 'ledger_rollback',
					'callback'     => static function () use ( $d ) {
						LedgerModule::handleRollback( $d );
					},
				)
			);
			EntryPointRegistry::add(
				array(
					'type'         => 'admin_post',
					'name'         => $d->prefix . 'ledger_force_restore',
					'capability'   => $d->capability,
					'nonce_action' => $d->prefix . 'ledger_force_restore',
					'callback'     => static function () use ( $d ) {
						LedgerModule::handleForceRestore( $d );
					},
				)
			);
		}
	}

	/**
	 * admin-post rollback handler (capability and nonce were checked by the registry).
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 */
	public static function handleRollback( ProductDescriptor $d ): void {
		$id   = isset( $_REQUEST['batch_id'] ) ? absint( wp_unslash( $_REQUEST['batch_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified by EntryPointRegistry.
		$args = array( 'rotosix_batch' => $id );
		try {
			$args['rotosix_job'] = ( new LedgerService( $d ) )->rollbackBatch( $id );
		} catch ( RollbackRejected $e ) {
			$args['rotosix_ledger_error'] = $e->reason();
		} catch ( BatchNotRollbackable $e ) {
			$args['rotosix_ledger_error'] = 'not_rollbackable';
		} catch ( BatchBusy $e ) {
			$args['rotosix_ledger_error'] = 'busy';
		} catch ( \Throwable $e ) { // E.g. JobsUnavailable or a database error: report instead of a fatal error page.
			$args['rotosix_ledger_error'] = $e instanceof JobsUnavailable ? 'jobs_unavailable' : 'rollback_failed';
		}
		$back = wp_get_referer();
		wp_safe_redirect( add_query_arg( $args, $back ? $back : admin_url() ) );
		exit;
	}

	/**
	 * admin-post force restore handler; the form must carry confirm=1 (second confirmation).
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 */
	public static function handleForceRestore( ProductDescriptor $d ): void {
		$id      = isset( $_REQUEST['row_id'] ) ? absint( wp_unslash( $_REQUEST['row_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$confirm = ! empty( $_REQUEST['confirm'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$args    = array( 'rotosix_row' => $id );
		try {
			( new LedgerService( $d ) )->forceRestore( $id, $confirm );
		} catch ( \Throwable $e ) {
			$args['rotosix_ledger_error'] = 'force_restore_failed';
		}
		$back = wp_get_referer();
		wp_safe_redirect( add_query_arg( $args, $back ? $back : admin_url() ) );
		exit;
	}

	/**
	 * No menu items: the rollback page is the product's (it lists Ledger::batches( rollbackable => true )).
	 *
	 * @param ProductDescriptor $d Product.
	 * @return array
	 */
	public function menuItems( ProductDescriptor $d ): array {
		return array();
	}

	/**
	 * No health tests.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return array
	 */
	public function healthTests( ProductDescriptor $d ): array {
		return array();
	}

	/**
	 * Cron events: the daily cleanup and its on-demand follow-up.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return array
	 */
	public function cronEvents( ProductDescriptor $d ): array {
		return array(
			LedgerCleanup::hook( $d )         => 'daily',
			LedgerCleanup::continueHook( $d ) => '',
		);
	}
}
