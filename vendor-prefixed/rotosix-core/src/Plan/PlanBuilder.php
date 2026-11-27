<?php
/**
 * Plan builder facade (CORE-FR-004).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Plan;

use Rotosix\CatalogRelay\Vendor\Core\Exception\InvalidArgument;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\Engine;
use Rotosix\CatalogRelay\Vendor\Core\Loader\Container;
use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;
use Rotosix\CatalogRelay\Vendor\Core\Loader\Schema;

/**
 * Creates plans: chunked building through the job engine (executable or preview-only) or a sealed header-only preview.
 */
final class PlanBuilder {

	const TTL = DAY_IN_SECONDS;

	/**
	 * Registered sources: product id => plan type => source.
	 *
	 * @var array<string,array<string,PlanSourceInterface>>
	 */
	private static $sources = array();

	/**
	 * Register a plan source.
	 *
	 * @param PlanSourceInterface $source Source.
	 * @return void
	 */
	public static function registerSource( PlanSourceInterface $source ): void {
		self::$sources[ Container::requireCurrent()->id ][ $source->planType() ] = $source;
	}

	/**
	 * Look up a source.
	 *
	 * @param ProductDescriptor $d    Product.
	 * @param string            $type Plan type.
	 * @return PlanSourceInterface|null
	 */
	public static function source( ProductDescriptor $d, string $type ): ?PlanSourceInterface {
		return self::$sources[ $d->id ][ $type ] ?? null;
	}

	/**
	 * Start building a plan.
	 *
	 * @param string $type   Plan type (a source must be registered).
	 * @param array  $params Params handed to the source.
	 * @param string $mode   executable|preview.
	 * @param array  $opts   inline_s (int).
	 * @return int Plan id.
	 * @throws InvalidArgument On unknown mode or type.
	 */
	public static function begin( string $type, array $params, string $mode = 'executable', array $opts = array() ): int {
		return self::beginFor( Container::requireCurrent(), $type, $params, $mode, $opts );
	}

	/**
	 * begin() for an explicit product.
	 *
	 * @param ProductDescriptor $d      Product.
	 * @param string            $type   Plan type.
	 * @param array             $params Params.
	 * @param string            $mode   Mode.
	 * @param array             $opts   Options.
	 * @return int
	 * @throws InvalidArgument On unknown mode or type.
	 */
	public static function beginFor( ProductDescriptor $d, string $type, array $params, string $mode = 'executable', array $opts = array() ): int {
		global $wpdb;
		if ( ! in_array( $mode, array( 'executable', 'preview' ), true ) ) {
			throw new InvalidArgument( 'Plan mode must be "executable" or "preview".' );
		}
		if ( ! self::source( $d, $type ) ) {
			throw new InvalidArgument( sprintf( 'No plan source registered for "%s".', $type ) );
		}
		PlanQuota::check( $d );
		$table = Schema::table( $d, 'plans' );
		$now   = time();
		$ok    = $wpdb->insert(
			$table,
			array(
				'plan_type'  => $type,
				'mode'       => $mode,
				'status'     => PlanStore::BUILDING,
				'created_by' => get_current_user_id(),
				'created_at' => gmdate( 'Y-m-d H:i:s', $now ),
				'expires_at' => gmdate( 'Y-m-d H:i:s', $now + self::TTL ),
			),
			array( '%s', '%s', '%s', '%d', '%s', '%s' )
		);
		if ( ! $ok ) {
			throw new \RuntimeException( 'Could not create the plan: ' . $wpdb->last_error );
		}
		$id = (int) $wpdb->insert_id;
		PlanStore::announce( $d, $id, PlanStore::BUILDING, $type, '' ); // Before enqueue(): an inline build may already seal it.
		try {
			$job = ( new Engine( $d ) )->enqueue(
				PlanBuildJob::TYPE,
				array(
					'plan_id' => $id,
					'params'  => $params,
				),
				$opts
			);
		} catch ( \Throwable $e ) {
			// The job may exist already (a listener threw after it was queued) and may have stored a batch inline: without
			// the plan row it stores nothing more and fails, so its operations go with the plan.
			$wpdb->delete( $table, array( 'id' => $id ), array( '%d' ) );
			$wpdb->delete( Schema::table( $d, 'plan_ops' ), array( 'plan_id' => $id ), array( '%d' ) );
			throw $e;
		}
		$wpdb->update( $table, array( 'build_job_id' => $job ), array( 'id' => $id ), array( '%d' ), array( '%d' ) );
		return $id;
	}

	/**
	 * Seal a preview computed by the product's own job: header only, no operations, no job (R3).
	 *
	 * @param string $type    Plan type.
	 * @param array  $summary Summary (stored as JSON).
	 * @param string $hash    64 hex characters computed by the product.
	 * @param array  $meta    Free-form meta.
	 * @return int Plan id.
	 * @throws InvalidArgument When the hash is not 64 hex characters.
	 */
	public static function sealPreview( string $type, array $summary, string $hash, array $meta = array() ): int {
		global $wpdb;
		$d = Container::requireCurrent();
		if ( ! preg_match( '/^[0-9a-fA-F]{64}$/', $hash ) ) {
			throw new InvalidArgument( 'The preview hash must be 64 hexadecimal characters.' );
		}
		PlanQuota::check( $d );
		$summary_json = (string) wp_json_encode( $summary, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$meta_json    = (string) wp_json_encode( $meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$now          = time();
		$ok           = $wpdb->insert(
			Schema::table( $d, 'plans' ),
			array(
				'plan_type'    => $type,
				'mode'         => 'preview',
				'status'       => PlanStore::READY,
				'content_hash' => strtolower( $hash ),
				'op_count'     => 0,
				'size_bytes'   => strlen( $summary_json ) + strlen( $meta_json ) + 256,
				'summary_json' => $summary_json,
				'meta_json'    => $meta_json,
				'created_by'   => get_current_user_id(),
				'created_at'   => gmdate( 'Y-m-d H:i:s', $now ),
				'expires_at'   => gmdate( 'Y-m-d H:i:s', $now + self::TTL ),
			),
			array( '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%d', '%s', '%s' )
		);
		if ( ! $ok ) {
			throw new \RuntimeException( 'Could not store the preview: ' . $wpdb->last_error );
		}
		$id = (int) $wpdb->insert_id;
		PlanStore::announce( $d, $id, PlanStore::READY, $type, '' );
		return $id;
	}

	/**
	 * Forget sources (tests).
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$sources = array();
	}
}
