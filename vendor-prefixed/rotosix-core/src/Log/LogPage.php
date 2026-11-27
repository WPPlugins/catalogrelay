<?php
/**
 * Activity log admin page.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Log;

use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;

/**
 * Simple searchable, keyset-paginated log table with CSV export.
 */
final class LogPage {

	/**
	 * Admin page slug.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return string
	 */
	public static function slug( ProductDescriptor $d ): string {
		return LogModule::pageSlug( $d );
	}

	/**
	 * Render the page.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 */
	public static function render( ProductDescriptor $d ): void {
		if ( ! current_user_can( $d->capability ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'catalogrelay' ), '', array( 'response' => 403 ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters on a capability-gated page.
		$q = array(
			'object_type' => isset( $_GET['object_type'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['object_type'] ) ) : '',
			'object_id'   => isset( $_GET['object_id'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['object_id'] ) ) : '',
			'level'       => isset( $_GET['level'] ) ? absint( $_GET['level'] ) : 0,
			'before_id'   => isset( $_GET['before_id'] ) ? absint( $_GET['before_id'] ) : 0,
		);
		// phpcs:enable
		$page = LogRepository::search( $d, $q );
		$slug = self::slug( $d );

		echo '<div class="wrap"><h1>' . esc_html__( 'Activity log', 'catalogrelay' ) . '</h1>';
		echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr( $slug ) . '" />';
		echo '<label>' . esc_html__( 'Object type', 'catalogrelay' ) . ' <input type="text" name="object_type" value="' . esc_attr( $q['object_type'] ) . '" /></label> ';
		echo '<label>' . esc_html__( 'Object ID', 'catalogrelay' ) . ' <input type="text" name="object_id" value="' . esc_attr( $q['object_id'] ) . '" /></label> ';
		echo '<label>' . esc_html__( 'Minimum level', 'catalogrelay' ) . ' <select name="level">';
		foreach ( array(
			0               => __( 'All', 'catalogrelay' ),
			Logger::INFO    => __( 'Info', 'catalogrelay' ),
			Logger::WARNING => __( 'Warning', 'catalogrelay' ),
			Logger::ERROR   => __( 'Error', 'catalogrelay' ),
		) as $value => $label ) {
			echo '<option value="' . esc_attr( (string) $value ) . '"' . selected( $q['level'], $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></label> ';
		echo '<button type="submit" class="button">' . esc_html__( 'Filter', 'catalogrelay' ) . '</button> ';
		$export = wp_nonce_url( self::exportUrl( $d, array_diff_key( $q, array( 'before_id' => 0 ) ) ), $d->prefix . 'export_log' );
		echo '<a class="button" href="' . esc_url( $export ) . '">' . esc_html__( 'Export CSV', 'catalogrelay' ) . '</a></form>';

		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Time (UTC)', 'catalogrelay' ), __( 'Level', 'catalogrelay' ), __( 'Event', 'catalogrelay' ), __( 'Object', 'catalogrelay' ), __( 'Details', 'catalogrelay' ) ) as $th ) {
			echo '<th scope="col">' . esc_html( $th ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( ! $page['rows'] ) {
			echo '<tr><td colspan="5">' . esc_html__( 'No events found.', 'catalogrelay' ) . '</td></tr>';
		}
		foreach ( $page['rows'] as $row ) {
			echo '<tr><td>' . esc_html( $row['ts_utc'] ) . '</td><td>' . esc_html( (string) $row['level'] ) . '</td><td>' . esc_html( $row['action'] ) . '</td><td>' . esc_html( trim( $row['object_type'] . ' ' . $row['object_id'] ) ) . '</td><td>' . esc_html( (string) $row['context'] ) . '</td></tr>';
		}
		echo '</tbody></table>';
		if ( null !== $page['next_before_id'] ) {
			$next = add_query_arg(
				urlencode_deep( // add_query_arg() does not encode the values it adds: "#", "&" or "+" in an object id.
					array_merge(
						$q,
						array(
							'page'      => $slug,
							'before_id' => $page['next_before_id'],
						)
					)
				),
				admin_url( 'admin.php' )
			);
			echo '<p><a href="' . esc_url( $next ) . '">' . esc_html__( 'Older events', 'catalogrelay' ) . '</a></p>';
		}
		echo '</div>';
	}

	/**
	 * Admin-post handler for the CSV export (capability and nonce are enforced by EntryPointRegistry).
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 */
	public static function export( ProductDescriptor $d ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- verified by EntryPointRegistry.
		$filters = array_filter(
			array(
				'object_type' => isset( $_GET['object_type'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['object_type'] ) ) : '',
				'object_id'   => isset( $_GET['object_id'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['object_id'] ) ) : '',
				'level'       => isset( $_GET['level'] ) ? absint( $_GET['level'] ) : 0,
				'action'      => isset( $_GET['event'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['event'] ) ) : '',
			)
		);
		// phpcs:enable
		CsvExporter::download( $d, $filters );
		exit;
	}

	/**
	 * URL of the CSV export (without its nonce) for the filters shown: object_type, object_id, level and event (the
	 * action; "action" itself names the admin-post handler). The export streams every matching row, not one page.
	 *
	 * @param ProductDescriptor $d       Product.
	 * @param array             $filters Filters.
	 * @return string
	 */
	public static function exportUrl( ProductDescriptor $d, array $filters = array() ): string {
		$args = array_intersect_key( array_filter( $filters ), array_flip( array( 'object_type', 'object_id', 'level', 'event' ) ) );
		return add_query_arg( urlencode_deep( array_merge( $args, array( 'action' => $d->prefix . 'export_log' ) ) ), admin_url( 'admin-post.php' ) );
	}
}
