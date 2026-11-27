<?php
/**
 * WP-CLI command registration (CORE-FR-007).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Api;

use Rotosix\CatalogRelay\Vendor\Core\Loader\EntryPointRegistry;
use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;

/**
 * Registers `wp <slug> jobs|plan|ledger ...` for the declared modules and records every command in the
 * EntryPointRegistry. Only ever called when WP-CLI is running (AC-007-6).
 */
final class CliRegistrar {

	/**
	 * Register the commands with WP-CLI.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 */
	public static function register( ProductDescriptor $d ): void {
		if ( ! class_exists( '\WP_CLI' ) ) {
			return;
		}
		$commands = new CliCommands( $d, new WpCliIo() );
		$slug     = rtrim( $d->prefix, '_' );
		foreach ( self::definitions( $d, $commands ) as $name => $def ) {
			EntryPointRegistry::add(
				array(
					'type'       => 'cli',
					'name'       => $slug . ' ' . $name,
					'capability' => $d->capability,
					'callback'   => $def['handler'],
					'readonly'   => $def['readonly'],
				)
			);
			\WP_CLI::add_command(
				$slug . ' ' . $name,
				$def['handler'],
				array(
					'shortdesc' => $def['desc'],
					'synopsis'  => $def['synopsis'],
				)
			);
		}
	}

	/**
	 * Command table (name => handler, read-only flag, description, synopsis), restricted to the declared modules.
	 *
	 * @param ProductDescriptor $d        Product.
	 * @param CliCommands       $commands Logic.
	 * @return array
	 */
	public static function definitions( ProductDescriptor $d, CliCommands $commands ): array {
		$format = array(
			'type'     => 'assoc',
			'name'     => 'format',
			'optional' => true,
			'default'  => 'table',
			'options'  => CliCommands::FORMATS,
		);
		$wait   = array(
			'type'     => 'flag',
			'name'     => 'wait',
			'optional' => true,
		);
		$tmo    = array(
			'type'     => 'assoc',
			'name'     => 'timeout',
			'optional' => true,
		);
		$pos    = static function ( string $name ): array {
			return array(
				'type'     => 'positional',
				'name'     => $name,
				'optional' => false,
			);
		};
		$out    = array();
		if ( in_array( 'jobs', $d->modules, true ) ) {
			$out['jobs status'] = array(
				'handler'  => static function ( $args, $assoc ) use ( $commands ) {
					$commands->jobsStatus( (array) $args, (array) $assoc );
				},
				'readonly' => true,
				'desc'     => 'Show the progress of a background job (--wait drives it to the end).',
				'synopsis' => array( $pos( 'id' ), $wait, $tmo, $format ),
			);
			foreach ( array( 'pause', 'resume', 'cancel', 'recover' ) as $action ) {
				$out[ 'jobs ' . $action ] = array(
					'handler'  => static function ( $args, $assoc ) use ( $commands, $action ) {
						$commands->jobsControl( $action, (array) $args, (array) $assoc );
					},
					'readonly' => false,
					'desc'     => ucfirst( $action ) . ' a background job.',
					'synopsis' => array( $pos( 'id' ), $format ),
				);
			}
		}
		if ( in_array( 'plans', $d->modules, true ) ) {
			$out['plan show']    = array(
				'handler'  => static function ( $args, $assoc ) use ( $commands ) {
					$commands->planShow( (array) $args, (array) $assoc );
				},
				'readonly' => true,
				'desc'     => 'Show the summary of a change plan.',
				'synopsis' => array( $pos( 'id' ), $format ),
			);
			$out['plan confirm'] = array(
				'handler'  => static function ( $args, $assoc ) use ( $commands ) {
					$commands->planConfirm( (array) $args, (array) $assoc );
				},
				'readonly' => false,
				'desc'     => 'Confirm a plan and start its execution job (prints the job id).',
				'synopsis' => array(
					$pos( 'id' ),
					array(
						'type'     => 'assoc',
						'name'     => 'hash',
						'optional' => false,
					),
					$wait,
					$tmo,
					$format,
				),
			);
		}
		if ( in_array( 'ledger', $d->modules, true ) ) {
			$out['ledger rollback'] = array(
				'handler'  => static function ( $args, $assoc ) use ( $commands ) {
					$commands->ledgerRollback( (array) $args, (array) $assoc );
				},
				'readonly' => false,
				'desc'     => 'Roll a ledger batch back (prints the job id).',
				'synopsis' => array( $pos( 'batch_id' ), $wait, $tmo, $format ),
			);
		}
		return $out;
	}
}
