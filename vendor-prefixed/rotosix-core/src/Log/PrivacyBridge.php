<?php
/**
 * WordPress privacy export/erase integration.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Log;

use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;
use Rotosix\CatalogRelay\Vendor\Core\Loader\Schema;

/**
 * Registers one exporter/eraser per product. They locate rows by subject_hash and then append the product's
 * own callbacks (LogPolicy::$privacy), merging the results. With the ledger module, a second exporter lists the
 * subject's rollback snapshots (the eraser erases them with the log).
 */
final class PrivacyBridge {

	const PER_PAGE = 100;

	/**
	 * Hook the exporter and eraser.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 */
	public static function register( ProductDescriptor $d ): void {
		$key = $d->prefix . 'core-log';
		add_filter(
			'wp_privacy_personal_data_exporters',
			static function ( $exporters ) use ( $d, $key ) {
				$exporters[ $key ] = array(
					/* translators: %s: product name */
					'exporter_friendly_name' => sprintf( __( '%s activity log', 'catalogrelay' ), $d->displayName() ),
					'callback'               => static function ( $email, $page = 1 ) use ( $d ) {
						return PrivacyBridge::export( $d, (string) $email, (int) $page );
					},
				);
				if ( $d->hasModule( 'ledger' ) ) {
					$exporters[ $d->prefix . 'core-ledger' ] = array(
						/* translators: %s: product name */
						'exporter_friendly_name' => sprintf( __( '%s rollback snapshots', 'catalogrelay' ), $d->displayName() ),
						'callback'               => static function ( $email, $page = 1 ) use ( $d ) {
							return \Rotosix\CatalogRelay\Vendor\Core\Ledger\LedgerPrivacy::export( $d, (string) $email, (int) $page );
						},
					);
				}
				return $exporters;
			}
		);
		add_filter(
			'wp_privacy_personal_data_erasers',
			static function ( $erasers ) use ( $d, $key ) {
				$erasers[ $key ] = array(
					/* translators: %s: product name */
					'eraser_friendly_name' => sprintf( __( '%s activity log', 'catalogrelay' ), $d->displayName() ),
					'callback'             => static function ( $email, $page = 1 ) use ( $d ) {
						return PrivacyBridge::erase( $d, (string) $email, (int) $page );
					},
				);
				return $erasers;
			}
		);
	}

	/**
	 * Export events for an email address.
	 *
	 * @param ProductDescriptor $d     Product.
	 * @param string            $email Email.
	 * @param int               $page  1-based page.
	 * @return array {data:array[], done:bool}
	 */
	public static function export( ProductDescriptor $d, string $email, int $page ): array {
		global $wpdb;
		$table    = Schema::table( $d, $d->logPolicy()->table );
		$page     = max( 1, $page );
		$personal = self::personalColumns( $d );
		// One %i per declared column (names validated by LogPolicy); values go through prepare(). Newest first: WordPress asks
		// for each page in its own request, and the trims delete the oldest rows in between, which with oldest-first paging
		// shifted rows still to come below the next offset (they were never exported).
		$sql  = 'SELECT id, ts_utc, action, object_type, object_id' . str_repeat( ', %i', count( $personal ) ) . ' FROM %i WHERE subject_hash = %s ORDER BY id DESC LIMIT %d OFFSET %d';
		$args = array_merge( array_keys( $personal ), array( $table, Redactor::subjectHash( $email ), self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE ) );
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- dynamic but whitelisted identifiers.
		$rows = is_array( $rows ) ? $rows : array();
		$data = array();
		foreach ( $rows as $row ) {
			$item = array(
				array(
					'name'  => __( 'Time (UTC)', 'catalogrelay' ),
					'value' => $row['ts_utc'],
				),
				array(
					'name'  => __( 'Event', 'catalogrelay' ),
					'value' => $row['action'],
				),
				array(
					'name'  => __( 'Object', 'catalogrelay' ),
					'value' => trim( $row['object_type'] . ' ' . $row['object_id'] ),
				),
			);
			foreach ( $personal as $column => $label ) {
				if ( '' !== (string) $row[ $column ] ) {
					$item[] = array(
						'name'  => $label,
						'value' => (string) $row[ $column ],
					);
				}
			}
			$data[] = array(
				'group_id'    => $d->prefix . 'log',
				'group_label' => __( 'Activity log', 'catalogrelay' ),
				'item_id'     => $d->prefix . 'log-' . $row['id'],
				'data'        => $item,
			);
		}
		$result = array(
			'data' => $data,
			'done' => count( $rows ) < self::PER_PAGE,
		);
		if ( isset( $d->logPolicy()->privacy['exporter'] ) ) {
			$extra          = (array) call_user_func( $d->logPolicy()->privacy['exporter'], $email, $page );
			$result['data'] = array_merge( $result['data'], (array) ( $extra['data'] ?? array() ) );
			$result['done'] = $result['done'] && ! empty( $extra['done'] );
		}
		return $result;
	}

	/**
	 * Anonymise events for an email address.
	 *
	 * @param ProductDescriptor $d     Product.
	 * @param string            $email Email.
	 * @param int               $page  1-based page (unused: one pass erases everything).
	 * @return array {items_removed:bool, items_retained:bool, messages:array, done:bool}
	 */
	public static function erase( ProductDescriptor $d, string $email, int $page ): array {
		global $wpdb;
		$table    = Schema::table( $d, $d->logPolicy()->table );
		$personal = array_keys( self::personalColumns( $d ) );
		// The declared personal columns are emptied too (one %i each, names validated by LogPolicy).
		$sql    = 'UPDATE %i SET context = %s, actor_type = %s, subject_hash = NULL' . str_repeat( ", %i = ''", count( $personal ) ) . ' WHERE subject_hash = %s';
		$args   = array_merge( array( $table, '{"anonymized":true}', 'erased' ), $personal, array( Redactor::subjectHash( $email ) ) );
		$n      = $wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- dynamic but whitelisted identifiers.
		$kept   = 0;
		$ledger = $d->hasModule( 'ledger' ) ? \Rotosix\CatalogRelay\Vendor\Core\Ledger\LedgerPrivacy::erase( $d, $email, $kept ) : 0;
		$res    = array(
			'items_removed'  => ( is_int( $n ) && $n > 0 ) || $ledger > 0,
			'items_retained' => $kept > 0,
			'messages'       => $kept > 0 ? array( __( 'Some quarantined objects holding personal data could not be deleted yet; they are deleted when their quarantine ends.', 'catalogrelay' ) ) : array(),
			'done'           => true,
		);
		if ( isset( $d->logPolicy()->privacy['eraser'] ) ) {
			$extra                 = (array) call_user_func( $d->logPolicy()->privacy['eraser'], $email, $page );
			$res['items_removed']  = $res['items_removed'] || ! empty( $extra['items_removed'] );
			$res['items_retained'] = $res['items_retained'] || ! empty( $extra['items_retained'] );
			$res['messages']       = array_merge( $res['messages'], (array) ( $extra['messages'] ?? array() ) );
			$res['done']           = ! isset( $extra['done'] ) || (bool) $extra['done'];
		}
		return $res;
	}

	/**
	 * Personal appended columns declared by the product: column => label.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return array<string,string>
	 */
	private static function personalColumns( ProductDescriptor $d ): array {
		$out = array();
		foreach ( (array) ( $d->logPolicy()->privacy['columns'] ?? array() ) as $column => $label ) {
			$out[ (string) $column ] = is_string( $label ) ? $label : (string) call_user_func( $label );
		}
		return $out;
	}
}
