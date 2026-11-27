<?php
/**
 * Site Health check runner (AC-006-2).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Notify;

/**
 * Runs a product check with a five second limit. PHP cannot interrupt a callback, so the limit is cooperative: the callback
 * receives a Deadline and should poll it; a check that overruns, throws or returns nothing is reported as "could not complete"
 * (status recommended) instead of a made-up result. Results are normalised to a valid Site Health shape.
 */
final class HealthCheck {

	const LIMIT_S  = 5.0;
	const STATUSES = array( 'good', 'recommended', 'critical' );

	/**
	 * Wrap a check callback.
	 *
	 * @param callable $callback Callback( Deadline $deadline ): array|null.
	 * @param string   $testId   Site Health test id.
	 * @param float    $limit    Seconds.
	 * @return callable
	 */
	public static function wrap( callable $callback, string $testId, float $limit = self::LIMIT_S ): callable {
		return static function () use ( $callback, $testId, $limit ) {
			return HealthCheck::run( $callback, $testId, $limit );
		};
	}

	/**
	 * Run a check.
	 *
	 * @param callable $callback Callback.
	 * @param string   $testId   Test id.
	 * @param float    $limit    Seconds.
	 * @return array Site Health result.
	 */
	public static function run( callable $callback, string $testId, float $limit = self::LIMIT_S ): array {
		$start    = microtime( true );
		$deadline = new Deadline( $limit );
		try {
			$result = call_user_func( $callback, $deadline );
		} catch ( \Throwable $e ) {
			return self::incomplete( $testId );
		}
		if ( ! is_array( $result ) || microtime( true ) - $start > $limit ) {
			return self::incomplete( $testId );
		}
		return self::normalize( $result, $testId );
	}

	/**
	 * Fill in missing keys and force a valid status.
	 *
	 * @param array  $result Raw result.
	 * @param string $testId Test id.
	 * @return array
	 */
	public static function normalize( array $result, string $testId ): array {
		$status = isset( $result['status'] ) && in_array( $result['status'], self::STATUSES, true ) ? $result['status'] : 'recommended';
		return array_merge(
			array(
				'label'       => '',
				'badge'       => array(
					'label' => 'Rotosix',
					'color' => 'blue',
				),
				'description' => '',
				'actions'     => '',
				'test'        => $testId,
			),
			$result,
			array( 'status' => $status )
		);
	}

	/**
	 * Result for a check that did not finish.
	 *
	 * @param string $testId Test id.
	 * @return array
	 */
	public static function incomplete( string $testId ): array {
		return self::normalize(
			array(
				'label'       => __( 'The check could not be completed', 'catalogrelay' ),
				'status'      => 'recommended',
				'description' => '<p>' . esc_html__( 'The check took longer than five seconds or failed, so it was stopped. Try again later.', 'catalogrelay' ) . '</p>',
			),
			$testId
		);
	}
}
