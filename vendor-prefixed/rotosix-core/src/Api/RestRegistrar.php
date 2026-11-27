<?php
/**
 * REST scaffolding (CORE-FR-007).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Api;

use Rotosix\CatalogRelay\Vendor\Core\Loader\EntryPointRegistry;
use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;

/**
 * Registers `{slug}/v1` routes for the declared modules: GET jobs/<id>, POST jobs/<id>/(pause|resume|cancel|recover),
 * GET plans/<id>, POST plans/<id>/confirm, POST ledger/batches/<id>/rollback. Every route is recorded in the
 * EntryPointRegistry with its capability and permission callback.
 *
 * Authentication: WordPress core only honours cookie logins that carry a valid X-WP-Nonce and lets application
 * passwords through, so mutating routes need "cookie + nonce or application password" (AC-007-1). A route without the
 * capability answers 401 (not logged in) or 403 with the unified error body.
 */
final class RestRegistrar {

	/**
	 * Hook the registration into rest_api_init.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 */
	public static function hook( ProductDescriptor $d ): void {
		add_action(
			'rest_api_init',
			static function () use ( $d ) {
				self::register( $d );
			}
		);
	}

	/**
	 * REST namespace of a product.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return string
	 */
	public static function restNamespace( ProductDescriptor $d ): string {
		return rtrim( $d->prefix, '_' ) . '/v1';
	}

	/**
	 * Register the routes (call inside rest_api_init).
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 */
	public static function register( ProductDescriptor $d ): void {
		$ns   = self::restNamespace( $d );
		$perm = static function () use ( $d ) {
			if ( current_user_can( $d->capability ) ) {
				return true;
			}
			return ErrorFactory::error(
				'rest_forbidden',
				__( 'Sorry, you are not allowed to do that.', 'catalogrelay' ),
				function_exists( 'rest_authorization_required_code' ) ? rest_authorization_required_code() : 401
			);
		};
		$id   = array(
			'type'              => 'integer',
			'required'          => true,
			'sanitize_callback' => 'absint',
			'validate_callback' => array( self::class, 'validId' ),
		);
		$mods = $d->modules;
		if ( in_array( 'jobs', $mods, true ) ) {
			self::route(
				$ns,
				'/jobs/(?P<id>[^/]+)',
				\WP_REST_Server::READABLE,
				$perm,
				$d,
				array( 'id' => $id ),
				static function ( \WP_REST_Request $r ) use ( $d ) {
					return Operations::jobStatus( $d, (int) $r['id'] );
				}
			);
			self::route(
				$ns,
				'/jobs/(?P<id>[^/]+)/(?P<action>pause|resume|cancel|recover)',
				\WP_REST_Server::CREATABLE,
				$perm,
				$d,
				array( 'id' => $id ),
				static function ( \WP_REST_Request $r ) use ( $d ) {
					return Operations::jobControl( $d, (int) $r['id'], (string) $r['action'] );
				}
			);
		}
		if ( in_array( 'plans', $mods, true ) ) {
			self::route(
				$ns,
				'/plans/(?P<id>[^/]+)',
				\WP_REST_Server::READABLE,
				$perm,
				$d,
				array( 'id' => $id ),
				static function ( \WP_REST_Request $r ) use ( $d ) {
					return Operations::planSummary( $d, (int) $r['id'] );
				}
			);
			self::route(
				$ns,
				'/plans/(?P<id>[^/]+)/confirm',
				\WP_REST_Server::CREATABLE,
				$perm,
				$d,
				array(
					'id'        => $id,
					'hash_seen' => array(
						'type'              => 'string',
						'required'          => true,
						'validate_callback' => array( self::class, 'validText' ),
					),
				),
				static function ( \WP_REST_Request $r ) use ( $d ) {
					return Operations::planConfirm( $d, (int) $r['id'], (string) $r['hash_seen'] );
				},
				202
			);
		}
		if ( in_array( 'ledger', $mods, true ) ) {
			self::route(
				$ns,
				'/ledger/batches/(?P<id>[^/]+)/rollback',
				\WP_REST_Server::CREATABLE,
				$perm,
				$d,
				array( 'id' => $id ),
				static function ( \WP_REST_Request $r ) use ( $d ) {
					return Operations::ledgerRollback( $d, (int) $r['id'] );
				},
				202
			);
		}
	}

	/**
	 * Argument validator: a positive integer id (a failure answers 400 naming the parameter).
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	public static function validId( $value ): bool {
		return ( is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) ) && (int) $value > 0;
	}

	/**
	 * Argument validator: a non-empty string.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	public static function validText( $value ): bool {
		return is_string( $value ) && '' !== trim( $value );
	}

	/**
	 * Record and register one route.
	 *
	 * @param string            $ns      Namespace.
	 * @param string            $route   Route pattern.
	 * @param string            $methods HTTP methods.
	 * @param callable          $perm    Permission callback.
	 * @param ProductDescriptor $d       Product.
	 * @param array             $args    Argument definitions.
	 * @param callable          $handler Returns the response data or throws.
	 * @param int               $status  Success status.
	 * @return void
	 */
	private static function route( string $ns, string $route, string $methods, callable $perm, ProductDescriptor $d, array $args, callable $handler, int $status = 200 ): void {
		$callback = static function ( \WP_REST_Request $request ) use ( $handler, $status ) {
			try {
				return new \WP_REST_Response( $handler( $request ), $status );
			} catch ( \Throwable $e ) {
				return ErrorFactory::wpError( $e );
			}
		};
		EntryPointRegistry::add(
			array(
				'type'                => 'rest',
				'name'                => $ns . $route,
				'capability'          => $d->capability,
				'permission_callback' => $perm,
				'callback'            => $callback,
				'methods'             => $methods,
			)
		);
		register_rest_route(
			$ns,
			$route,
			array(
				'methods'             => $methods,
				'callback'            => $callback,
				'permission_callback' => $perm,
				'args'                => $args,
			)
		);
	}
}
