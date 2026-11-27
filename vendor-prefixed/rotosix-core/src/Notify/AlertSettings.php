<?php
/**
 * Settings group for alerts.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Notify;

use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;
use Rotosix\CatalogRelay\Vendor\Core\Settings\SettingsStore;

/**
 * A ready-made settings group (recipient email, webhook URL, webhook signing secret) for products that send alerts.
 * Add it to ProductDescriptor::$settings['groups']; the field ids match ProductDescriptor::$alerts.
 * An invalid recipient or a webhook target that is not a public https endpoint fails the save (AC-006-4, AC-006-6).
 */
final class AlertSettings {

	/**
	 * Group definition.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return array
	 */
	public static function group( ProductDescriptor $d ): array {
		return array(
			'id'     => 'alerts',
			'title'  => static function () {
				return __( 'Alerts', 'catalogrelay' );
			},
			'fields' => array(
				array(
					'id'    => (string) $d->alerts['email'],
					'type'  => 'email',
					'label' => static function () {
						return __( 'Alert email (default: site administrator)', 'catalogrelay' );
					},
				),
				array(
					'id'       => (string) $d->alerts['webhook_url'],
					'type'     => 'url',
					'label'    => static function () {
						return __( 'Webhook URL (https only)', 'catalogrelay' );
					},
					'validate' => static function ( $value ) use ( $d ) {
						// The stored URL is not resolved again on every save (a DNS hiccup must not block saving other
						// settings); every delivery checks the target again (AlertDispatcher).
						if ( (string) SettingsStore::get( $d, (string) $d->alerts['webhook_url'], '' ) === (string) $value ) {
							return null;
						}
						$check = SsrfGuard::check( $d, (string) $value );
						if ( $check['ok'] ) {
							return null;
						}
						switch ( $check['reason'] ) {
							case 'not_https':
								return __( 'The webhook URL must use https.', 'catalogrelay' );
							case 'unresolvable':
								return __( 'The host name of the webhook URL could not be resolved. Check it and try again.', 'catalogrelay' );
							case 'credentials_in_url':
								return __( 'The webhook URL must not contain a user name or password.', 'catalogrelay' );
							case 'ipv6_only':
								return __( 'The webhook host must be reachable over IPv4: WordPress sends webhooks over IPv4 only.', 'catalogrelay' );
							default:
								return __( 'The webhook URL must point to a public host.', 'catalogrelay' );
						}
					},
				),
				array(
					'id'     => (string) $d->alerts['webhook_secret'],
					'type'   => 'text',
					'secret' => true,
					'label'  => static function () {
						return __( 'Webhook signing secret', 'catalogrelay' );
					},
				),
			),
		);
	}
}
