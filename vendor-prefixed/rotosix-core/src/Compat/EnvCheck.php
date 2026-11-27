<?php
/**
 * Environment self-check (CORE-FR-011).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Compat;

use Rotosix\CatalogRelay\Vendor\Core\Jobs\Scheduler;
use Rotosix\CatalogRelay\Vendor\Core\Loader\Migrator;
use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;
use Rotosix\CatalogRelay\Vendor\Core\Loader\Schema;

/**
 * Produces check rows {id, label, status(good|recommended|critical), result, advice} for Site Health and the settings page.
 * Never decides anything for the product: it only reports (for example the production flag).
 */
final class EnvCheck {

	/**
	 * Whether the site reports itself as a production environment.
	 *
	 * @return bool
	 */
	public static function isProduction(): bool {
		return 'production' === wp_get_environment_type();
	}

	/**
	 * Required PHP extensions that are not loaded.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return string[]
	 */
	public static function missingExtensions( ProductDescriptor $d ): array {
		return array_values(
			array_filter(
				$d->requiredExtensions,
				static function ( $ext ) {
					return ! extension_loaded( $ext );
				}
			)
		);
	}

	/**
	 * Run all checks.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return array<int,array>
	 */
	public static function run( ProductDescriptor $d ): array {
		$rows = array();
		$req  = $d->requirements;

		$wp     = get_bloginfo( 'version' );
		$wp_min = $req['wp'] ?? '';
		$ok     = '' === $wp_min || version_compare( Gate::release( $wp ), $wp_min, '>=' );
		$rows[] = self::row( 'wp', __( 'WordPress', 'catalogrelay' ), $ok ? 'good' : 'critical', $wp, $ok ? '' : sprintf( /* translators: %s: version */ __( 'Update WordPress to %s or newer.', 'catalogrelay' ), $wp_min ) );

		$php_min = $req['php'] ?? '';
		$ok      = '' === $php_min || version_compare( PHP_VERSION, $php_min, '>=' );
		$rows[]  = self::row( 'php', __( 'PHP', 'catalogrelay' ), $ok ? 'good' : 'critical', PHP_VERSION, $ok ? '' : sprintf( /* translators: %s: version */ __( 'Ask your host to upgrade PHP to %s or newer.', 'catalogrelay' ), $php_min ) );

		if ( defined( 'WC_VERSION' ) ) {
			$woo_min = $req['woo'] ?? '';
			$ok      = '' === $woo_min || version_compare( WC_VERSION, $woo_min, '>=' );
			$rows[]  = self::row( 'woocommerce', __( 'WooCommerce', 'catalogrelay' ), $ok ? 'good' : 'critical', WC_VERSION, $ok ? '' : sprintf( /* translators: %s: version */ __( 'Update WooCommerce to %s or newer.', 'catalogrelay' ), $woo_min ) );
		} else {
			$needed = ! empty( $req['woo_required'] );
			$rows[] = self::row( 'woocommerce', __( 'WooCommerce', 'catalogrelay' ), $needed ? 'critical' : 'recommended', __( 'Not active', 'catalogrelay' ), $needed ? __( 'Install and activate WooCommerce.', 'catalogrelay' ) : __( 'WooCommerce features are turned off until WooCommerce is active.', 'catalogrelay' ) );
		}

		if ( $d->hasModule( 'jobs' ) ) {
			$as     = Scheduler::status();
			$ok     = '' === $as;
			$rows[] = self::row( 'action_scheduler', __( 'Action Scheduler', 'catalogrelay' ), $ok ? 'good' : 'critical', $ok ? __( 'Available', 'catalogrelay' ) : __( 'Not available', 'catalogrelay' ) . ' (' . $as . ')', $ok ? '' : __( 'Batch processing is unavailable: it needs the Action Scheduler that ships with WooCommerce.', 'catalogrelay' ) );
			$cron   = (bool) apply_filters( $d->prefix . 'core_cron_disabled', defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON );
			$rows[] = self::row(
				'wp_cron',
				__( 'WP-Cron', 'catalogrelay' ),
				$cron ? 'recommended' : 'good',
				$cron ? __( 'Disabled', 'catalogrelay' ) : __( 'Enabled', 'catalogrelay' ),
				$cron ? __( 'WP-Cron is disabled, so queued jobs only run when a real server cron or WP-CLI drives the queue (for example "wp action-scheduler run" every minute). Job status stays visible meanwhile.', 'catalogrelay' ) : ''
			);
		}

		$missing = self::missingExtensions( $d );
		if ( $d->requiredExtensions ) {
			$rows[] = self::row(
				'extensions',
				__( 'PHP extensions', 'catalogrelay' ),
				$missing ? 'critical' : 'good',
				$missing
					/* translators: %s: comma-separated list of the missing items (PHP extensions or database tables) */
					? sprintf( __( 'Missing: %s', 'catalogrelay' ), implode( ', ', $missing ) )
					: __( 'All present', 'catalogrelay' ),
				$missing ? __( 'Enable the missing extensions; features that need them are turned off.', 'catalogrelay' ) : ''
			);
		}

		$absent = array();
		foreach ( array_merge( Schema::tableNames( $d ), Schema::declaredTableNames( $d ) ) as $table ) {
			if ( ! Migrator::tableExists( $table ) ) {
				$absent[] = $table;
			}
		}
		$rows[] = self::row(
			'tables',
			__( 'Database tables', 'catalogrelay' ),
			$absent ? 'critical' : 'good',
			$absent
				/* translators: %s: comma-separated list of the missing items (PHP extensions or database tables) */
				? sprintf( __( 'Missing: %s', 'catalogrelay' ), implode( ', ', $absent ) )
				: __( 'All present', 'catalogrelay' ),
			$absent ? __( 'Deactivate and reactivate the plugin to recreate the tables.', 'catalogrelay' ) : ''
		);

		$type   = wp_get_environment_type();
		$rows[] = self::row( 'environment', __( 'Environment type', 'catalogrelay' ), 'good', $type, self::isProduction() ? __( 'This site is flagged as production.', 'catalogrelay' ) : '' );
		return $rows;
	}

	/**
	 * Build a row.
	 *
	 * @param string $id     Id.
	 * @param string $label  Label.
	 * @param string $status good|recommended|critical.
	 * @param string $result Result text.
	 * @param string $advice Advice text.
	 * @return array
	 */
	private static function row( string $id, string $label, string $status, string $result, string $advice ): array {
		return array(
			'id'     => $id,
			'label'  => $label,
			'status' => $status,
			'result' => $result,
			'advice' => $advice,
		);
	}

	/**
	 * Plain-text report for support tickets (contains no secrets: only versions and statuses).
	 *
	 * @param array $rows Rows from run().
	 * @return string
	 */
	public static function asText( array $rows ): string {
		$lines = array();
		foreach ( $rows as $row ) {
			$line = $row['label'] . ': ' . $row['result'] . ' [' . $row['status'] . ']';
			if ( '' !== $row['advice'] ) {
				$line .= ' - ' . $row['advice'];
			}
			$lines[] = $line;
		}
		return implode( "\n", $lines );
	}

	/**
	 * Worst status across rows.
	 *
	 * @param array $rows Rows.
	 * @return string
	 */
	public static function worst( array $rows ): string {
		$order = array(
			'good'        => 0,
			'recommended' => 1,
			'critical'    => 2,
		);
		$worst = 'good';
		foreach ( $rows as $row ) {
			if ( $order[ $row['status'] ] > $order[ $worst ] ) {
				$worst = $row['status'];
			}
		}
		return $worst;
	}

	/**
	 * Site Health result for the environment test.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return array
	 */
	public static function siteHealthResult( ProductDescriptor $d ): array {
		$rows   = self::run( $d );
		$worst  = self::worst( $rows );
		$labels = array(
			'good'        => __( 'The environment meets all requirements', 'catalogrelay' ),
			'recommended' => __( 'The environment has recommendations', 'catalogrelay' ),
			'critical'    => __( 'The environment has problems', 'catalogrelay' ),
		);
		$html   = '<ul>';
		foreach ( $rows as $row ) {
			if ( 'good' !== $row['status'] ) {
				$html .= '<li>' . esc_html( $row['label'] . ': ' . $row['result'] . ' ' . $row['advice'] ) . '</li>';
			}
		}
		return array(
			'label'       => $labels[ $worst ],
			'status'      => $worst,
			'badge'       => array(
				'label' => 'Rotosix',
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html( $d->displayName() ) . '</p>' . $html . '</ul>',
			'actions'     => '',
			'test'        => $d->prefix . 'environment',
		);
	}

	/**
	 * Render the environment table with a copy-to-clipboard button.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 */
	public static function renderTable( ProductDescriptor $d ): void {
		$rows = self::run( $d );
		$id   = esc_attr( $d->prefix . 'env_text' );
		echo '<h2>' . esc_html__( 'Environment check', 'catalogrelay' ) . '</h2>';
		echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Check', 'catalogrelay' ) . '</th><th scope="col">' . esc_html__( 'Result', 'catalogrelay' ) . '</th><th scope="col">' . esc_html__( 'Recommendation', 'catalogrelay' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr><td>' . esc_html( $row['label'] ) . '</td><td>' . esc_html( $row['result'] . ' (' . $row['status'] . ')' ) . '</td><td>' . esc_html( $row['advice'] ) . '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<p><label for="' . $id . '" class="screen-reader-text">' . esc_html__( 'Environment report', 'catalogrelay' ) . '</label>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		echo '<textarea id="' . $id . '" readonly rows="6" class="large-text code">' . esc_textarea( self::asText( $rows ) ) . '</textarea></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<p><button type="button" class="button" data-rotosix-copy="' . $id . '">' . esc_html__( 'Copy to clipboard', 'catalogrelay' ) . '</button></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		wp_print_inline_script_tag(
			"document.querySelectorAll('[data-rotosix-copy]').forEach(function(b){b.addEventListener('click',function(){var t=document.getElementById(b.getAttribute('data-rotosix-copy'));t.select();if(navigator.clipboard){navigator.clipboard.writeText(t.value);}else{document.execCommand('copy');}});});"
		);
	}
}
