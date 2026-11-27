<?php
/**
 * Declarative settings page (CORE-FR-001).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Settings;

use Rotosix\CatalogRelay\Vendor\Core\Compat\EnvCheck;
use Rotosix\CatalogRelay\Vendor\Core\Lifecycle\ExportImport;
use Rotosix\CatalogRelay\Vendor\Core\Lifecycle\UninstallRunner;
use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;

/**
 * Renders, validates and saves the product's declared settings groups.
 *
 * Save flow (design 5.7): capability (403, no write) -> nonce (EntryPointRegistry) -> validate every field,
 * write only when all pass -> impact confirmation -> a single update_option.
 */
final class SettingsShell {

	/**
	 * Admin-post action name.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return string
	 */
	public static function action( ProductDescriptor $d ): string {
		return $d->prefix . 'save_settings';
	}

	/**
	 * Resolve a value that may be a callable returning a string. A string is always literal text, even when it happens
	 * to name a PHP function ("Log", "Date"); only closures and array callables are called.
	 *
	 * @param mixed  $value    String or callable.
	 * @param string $fallback Fallback.
	 * @return string
	 */
	public static function text( $value, string $fallback = '' ): string {
		if ( ! is_string( $value ) && is_callable( $value ) ) {
			$value = call_user_func( $value );
		}
		return is_scalar( $value ) && '' !== (string) $value ? (string) $value : $fallback;
	}

	/**
	 * Confirmation token binding a confirmation to one exact set of new values (and to what the confirmation page
	 * showed, e.g. the number of pending uninstall items).
	 *
	 * @param array $values New value tree, or a list of everything the confirmation is bound to.
	 * @return string
	 */
	public static function token( array $values ): string {
		return wp_hash( (string) wp_json_encode( $values ) );
	}

	/**
	 * Fingerprint of a field value as the form shows and posts it (the form's baseline, see handleSave()).
	 *
	 * @param array $field Field.
	 * @param mixed $value Stored value or submitted text.
	 * @return string
	 */
	private static function fingerprint( array $field, $value ): string {
		if ( 'checkbox' === ( $field['type'] ?? 'text' ) ) {
			$text = ! empty( $value ) && 'false' !== $value ? '1' : '0';
		} else {
			$text = is_scalar( $value ) ? str_replace( "\r\n", "\n", (string) $value ) : '';
		}
		return md5( $text );
	}

	/**
	 * Process a submission without side effects beyond the option writes.
	 *
	 * @param ProductDescriptor $d       Product.
	 * @param array             $input   Submitted field values keyed by field id (already unslashed).
	 * @param string            $confirm Confirmation token from the confirmation page.
	 * @param array             $form    Form state: "base" (field id => fingerprint of the value the form showed) and
	 *                                   "clear" (field id => truthy: remove that stored secret).
	 * @return array {status: saved|invalid|confirm|failed|forbidden, errors: array<id,string>, impacts: string[], token: string}
	 */
	public static function handleSave( ProductDescriptor $d, array $input, string $confirm = '', array $form = array() ): array {
		$result = array(
			'status'  => 'forbidden',
			'errors'  => array(),
			'impacts' => array(),
			'token'   => '',
		);
		if ( ! current_user_can( $d->capability ) ) {
			return $result;
		}
		$old    = SettingsStore::values( $d );
		$fields = SettingsStore::fields( $d );
		$base   = isset( $form['base'] ) && is_array( $form['base'] ) ? $form['base'] : array();
		$clear  = isset( $form['clear'] ) && is_array( $form['clear'] ) ? $form['clear'] : array();
		$submit = array();
		foreach ( $fields as $id => $field ) {
			if ( ! SettingsStore::canEdit( $field ) ) {
				continue;
			}
			if ( ! empty( $field['secret'] ) && ! empty( $clear[ $id ] ) ) {
				$submit[ $id ] = ''; // "Remove the stored secret".
				continue;
			}
			if ( ! array_key_exists( $id, $input ) ) {
				continue;
			}
			$raw = $input[ $id ];
			if ( ! empty( $field['secret'] ) && is_scalar( $raw ) && '' === (string) $raw ) {
				continue; // Blank secret input means "keep the stored secret".
			}
			// Left as the form showed it while the stored value changed since (a rule plan, a rollback, another admin):
			// the newer stored value is kept instead of being reverted by a stale form.
			if ( isset( $base[ $id ] ) && is_string( $base[ $id ] ) && hash_equals( $base[ $id ], self::fingerprint( $field, $raw ) )
				&& ! hash_equals( $base[ $id ], self::fingerprint( $field, Dot::get( $old, $id, '' ) ) ) ) {
				continue;
			}
			$submit[ $id ] = $raw;
		}
		list( $clean, $errors ) = Validator::validateAll( $fields, $submit, $old );
		if ( $errors ) {
			$result['status'] = 'invalid';
			$result['errors'] = $errors;
			return $result;
		}
		$all     = SettingsStore::apply( $old, $clean );
		$impacts = array_values( SettingsStore::impacts( $fields, $old, $all ) );
		// AC-010-3: while the switch ends up on (also when it defaults to on), pending items need one confirmation per
		// growth of their number; the runner deletes only while the acknowledged count covers what is pending.
		$pending = 0;
		if ( self::uninstallOn( $d, $all ) ) {
			$pending = UninstallRunner::pendingItems( $d->uninstallConfig() );
			if ( $pending > 0 && UninstallRunner::ackCovers( get_option( $d->prefix . 'uninstall_ack' ), $pending ) ) {
				$pending = 0;
			}
			if ( $pending > 0 ) {
				/* translators: %s: number of items */
				$impacts[] = sprintf( _n( 'Deleting data on uninstall is enabled while %s unrestored item or rollbackable batch still exists; it will be permanently lost.', 'Deleting data on uninstall is enabled while %s unrestored items or rollbackable batches still exist; they will be permanently lost.', $pending, 'catalogrelay' ), number_format_i18n( $pending ) );
			}
		}
		// Bound to the pending count as well: when it changed since the confirmation page, the page is shown again, so
		// the acknowledgement stored below is always the number the admin confirmed.
		$token = self::token( array( $all, $pending ) );
		if ( $impacts && ! hash_equals( $token, $confirm ) ) {
			$result['status']  = 'confirm';
			$result['impacts'] = $impacts;
			$result['token']   = $token;
			return $result;
		}

		if ( ! SettingsStore::persist( $d, $all ) ) {
			$result['status'] = 'failed';
			return $result;
		}
		if ( $pending > 0 ) {
			update_option(
				$d->prefix . 'uninstall_ack',
				array(
					'items' => $pending,
					'at'    => time(),
					'user'  => get_current_user_id(),
				),
				false
			);
		} elseif ( ! self::uninstallOn( $d, $all ) ) {
			delete_option( $d->prefix . 'uninstall_ack' );
		}
		$result['status'] = 'saved';
		return $result;
	}

	/**
	 * Whether the "delete data on uninstall" value is on.
	 *
	 * @param ProductDescriptor $d    Product.
	 * @param array             $tree Values.
	 * @return bool
	 */
	private static function uninstallOn( ProductDescriptor $d, array $tree ): bool {
		$default = 'delete' === $d->uninstallDefault;
		return (bool) filter_var( Dot::get( $tree, $d->uninstallKey, $default ), FILTER_VALIDATE_BOOLEAN );
	}

	/**
	 * Admin-post entry: process the POST and respond. A successful save redirects with "settings-updated"; the form
	 * with its errors, or the confirmation page, is shown by the settings page itself (admin header, menu and styles)
	 * from a short-lived per-user state named in the redirect. Typed secrets never go into that state or into the
	 * confirmation page: a secret waiting for a confirmation is kept server-side, bound to the confirmation token.
	 * Capability and nonce have already been enforced by the entry point registry.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 */
	public static function saveEntry( ProductDescriptor $d ): void {
		$name = $d->prefix . 'settings';
		// phpcs:disable WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified by EntryPointRegistry before this runs; values are validated by handleSave().
		$input = isset( $_POST[ $name ] ) && is_array( $_POST[ $name ] ) ? wp_unslash( $_POST[ $name ] ) : array();
		$token = isset( $_POST[ $d->prefix . 'confirm' ] ) && is_scalar( $_POST[ $d->prefix . 'confirm' ] ) ? sanitize_text_field( wp_unslash( (string) $_POST[ $d->prefix . 'confirm' ] ) ) : '';
		$form  = array(
			'base'  => isset( $_POST[ $name . '_base' ] ) && is_array( $_POST[ $name . '_base' ] ) ? array_filter( wp_unslash( $_POST[ $name . '_base' ] ), 'is_string' ) : array(),
			'clear' => isset( $_POST[ $name . '_clear' ] ) && is_array( $_POST[ $name . '_clear' ] ) ? array_filter( wp_unslash( $_POST[ $name . '_clear' ] ), 'is_scalar' ) : array(),
		);
		// phpcs:enable
		$input  = self::restoreSecrets( $d, $input, $token );
		$result = self::handleSave( $d, $input, $token, $form );
		if ( 'saved' === $result['status'] ) {
			wp_safe_redirect( add_query_arg( 'settings-updated', '1', admin_url( 'admin.php?page=' . $d->slug ) ) );
			exit;
		}
		$secrets = array();
		foreach ( SettingsStore::fields( $d ) as $id => $field ) {
			if ( ! empty( $field['secret'] ) && array_key_exists( $id, $input ) ) {
				$secrets[ $id ] = $input[ $id ];
			}
		}
		$typed = array_filter(
			$secrets,
			static function ( $value ) {
				return is_scalar( $value ) && '' !== (string) $value;
			}
		);
		if ( 'confirm' === $result['status'] && $typed ) {
			set_transient(
				self::stateKey( $d, 'secret' ),
				array(
					'token'  => $result['token'],
					'values' => $typed,
				),
				15 * MINUTE_IN_SECONDS
			);
		}
		set_transient( self::stateKey( $d, 'state' ), array_merge( $result, array( 'input' => array_diff_key( $input, $secrets ) ), $form ), 15 * MINUTE_IN_SECONDS );
		wp_safe_redirect( add_query_arg( 'rotosix_settings', $result['status'], admin_url( 'admin.php?page=' . $d->slug ) ) );
		exit;
	}

	/**
	 * Per-user transient holding the state handed from the save request to the settings page ("state") or a typed
	 * secret waiting for its confirmation ("secret").
	 *
	 * @param ProductDescriptor $d    Product.
	 * @param string            $kind "state" or "secret".
	 * @return string
	 */
	public static function stateKey( ProductDescriptor $d, string $kind ): string {
		return $d->prefix . 'settings_' . $kind . '_' . get_current_user_id();
	}

	/**
	 * Put back the secrets typed before a confirmation when the confirming POST carries that confirmation's token (a
	 * kept secret is used once, whatever the outcome).
	 *
	 * @param ProductDescriptor $d     Product.
	 * @param array             $input Submitted values.
	 * @param string            $token Posted confirmation token.
	 * @return array
	 */
	private static function restoreSecrets( ProductDescriptor $d, array $input, string $token ): array {
		$key   = self::stateKey( $d, 'secret' );
		$stash = get_transient( $key );
		if ( false === $stash ) {
			return $input;
		}
		delete_transient( $key );
		if ( '' === $token || ! is_array( $stash ) || ! isset( $stash['token'], $stash['values'] ) || ! is_string( $stash['token'] ) || ! is_array( $stash['values'] ) || ! hash_equals( $stash['token'], $token ) ) {
			return $input;
		}
		foreach ( $stash['values'] as $id => $value ) {
			if ( ! isset( $input[ $id ] ) || '' === $input[ $id ] ) {
				$input[ $id ] = $value;
			}
		}
		return $input;
	}

	/**
	 * The state saveEntry() handed to this page view (read once).
	 *
	 * @param ProductDescriptor $d Product.
	 * @return array|null
	 */
	private static function handedState( ProductDescriptor $d ): ?array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag set by the save redirect.
		$code = isset( $_GET['rotosix_settings'] ) ? sanitize_key( wp_unslash( $_GET['rotosix_settings'] ) ) : '';
		if ( '' === $code ) {
			return null;
		}
		$key   = self::stateKey( $d, 'state' );
		$state = get_transient( $key );
		delete_transient( $key );
		return is_array( $state ) && isset( $state['status'] ) && $code === $state['status'] ? $state : null;
	}

	/**
	 * Render the settings page (or the confirmation / error state).
	 *
	 * @param ProductDescriptor $d     Product.
	 * @param array|null        $state Result of handleSave() plus "input" (and the form's "base" and "clear"); null:
	 *                                 the state saveEntry() handed over, if any.
	 * @return void
	 */
	public static function render( ProductDescriptor $d, ?array $state = null ): void {
		if ( ! current_user_can( $d->capability ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'catalogrelay' ), '', array( 'response' => 403 ) );
		}
		if ( null === $state ) {
			$state = self::handedState( $d );
		}
		$title = self::text( $d->settings['page_title'] ?? null, $d->displayName() );
		echo '<div class="wrap"><h1>' . esc_html( $title ) . '</h1>';

		if ( null !== $state && 'confirm' === $state['status'] ) {
			self::renderConfirm( $d, $state );
			echo '</div>';
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag.
		if ( isset( $_GET['settings-updated'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved.', 'catalogrelay' ) . '</p></div>';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag set by the import redirect.
		$import = isset( $_GET['rotosix_import'] ) ? sanitize_key( wp_unslash( $_GET['rotosix_import'] ) ) : '';
		if ( '' !== $import ) {
			self::renderImportResult( $d, $import );
		}
		if ( null !== $state && 'invalid' === $state['status'] ) {
			echo '<div class="notice notice-error" role="alert"><p>' . esc_html__( 'Settings were not saved. Fix the highlighted fields and try again.', 'catalogrelay' ) . '</p></div>';
		}
		if ( null !== $state && 'failed' === $state['status'] ) {
			echo '<div class="notice notice-error" role="alert"><p>' . esc_html__( 'The settings could not be saved. Please try again.', 'catalogrelay' ) . '</p></div>';
		}
		if ( ! SettingsStore::hasSaved( $d ) && isset( $d->settings['empty_state'] ) && is_callable( $d->settings['empty_state'] ) ) {
			call_user_func( $d->settings['empty_state'] );
		}

		$values = SettingsStore::values( $d );
		$errors = $state['errors'] ?? array();
		$input  = $state['input'] ?? array();
		$clear  = isset( $state['clear'] ) && is_array( $state['clear'] ) ? $state['clear'] : array();
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::action( $d ) ) . '" />';
		wp_nonce_field( self::action( $d ) );
		foreach ( (array) ( $d->settings['groups'] ?? array() ) as $group ) {
			self::renderGroup( $d, $group, $values, $input, $errors, $clear );
		}
		// The baseline: what the form shows for each field, so that a save does not revert a value written meanwhile
		// by something else (see handleSave()). After an error the baseline of the first form is kept.
		$base = isset( $state['base'] ) && is_array( $state['base'] ) ? $state['base'] : array();
		foreach ( SettingsStore::fields( $d ) as $id => $field ) {
			if ( ! empty( $field['secret'] ) || ! SettingsStore::canEdit( $field ) ) {
				continue;
			}
			$fp = isset( $base[ $id ] ) && is_string( $base[ $id ] ) ? $base[ $id ] : self::fingerprint( $field, Dot::get( $values, $id, '' ) );
			echo '<input type="hidden" name="' . esc_attr( $d->prefix . 'settings_base[' . $id . ']' ) . '" value="' . esc_attr( $fp ) . '" />';
		}
		submit_button( __( 'Save settings', 'catalogrelay' ) );
		echo '</form>';

		self::renderTools( $d );
		echo '</div>';
	}

	/**
	 * Notice for the settings import that redirected here. The redirect carries the code; the message and per-field
	 * errors come from the short-lived result ExportImport::uploadEntry() stored for this user (read once).
	 *
	 * @param ProductDescriptor $d    Product.
	 * @param string            $code "ok" or a failure code of ExportImport::import().
	 * @return void
	 */
	private static function renderImportResult( ProductDescriptor $d, string $code ): void {
		$key    = ExportImport::resultKey( $d );
		$result = get_transient( $key );
		delete_transient( $key );
		if ( 'ok' === $code ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings imported.', 'catalogrelay' ) . '</p></div>';
			return;
		}
		$known   = is_array( $result ) && isset( $result['code'] ) && $code === $result['code'];
		$message = $known && isset( $result['message'] ) && is_string( $result['message'] ) ? $result['message'] : __( 'The settings were not imported.', 'catalogrelay' );
		$errors  = $known && isset( $result['errors'] ) && is_array( $result['errors'] ) ? $result['errors'] : array();
		echo '<div class="notice notice-error" role="alert"><p>' . esc_html( $message ) . '</p>';
		if ( $errors ) {
			$fields = SettingsStore::fields( $d );
			echo '<ul>';
			foreach ( $errors as $id => $error ) {
				$label = isset( $fields[ $id ] ) ? self::text( $fields[ $id ]['label'] ?? null, (string) $id ) : (string) $id;
				echo '<li>' . esc_html( $label . ': ' . ( is_scalar( $error ) ? (string) $error : '' ) ) . '</li>';
			}
			echo '</ul>';
		}
		echo '</div>';
	}

	/**
	 * Render one settings group.
	 *
	 * @param ProductDescriptor $d      Product.
	 * @param array             $group  Group declaration.
	 * @param array             $values Current values.
	 * @param array             $input  Submitted values (re-render after errors).
	 * @param array             $errors Errors by field id.
	 * @param array             $clear  Secret fields whose "remove" box was ticked (re-render).
	 * @return void
	 */
	private static function renderGroup( ProductDescriptor $d, array $group, array $values, array $input, array $errors, array $clear ): void {
		$rows = array();
		foreach ( (array) ( $group['fields'] ?? array() ) as $field ) {
			if ( empty( $field['id'] ) || ! SettingsStore::canEdit( $field ) ) {
				continue;
			}
			$rows[] = $field;
		}
		if ( ! $rows ) {
			return;
		}
		$gtitle = self::text( $group['title'] ?? null );
		if ( '' !== $gtitle ) {
			echo '<h2>' . esc_html( $gtitle ) . '</h2>';
		}
		echo '<table class="form-table" role="presentation"><tbody>';
		foreach ( $rows as $field ) {
			$id     = $field['id'];
			$value  = array_key_exists( $id, $input ) ? $input[ $id ] : Dot::get( $values, $id, '' );
			$stored = Dot::get( $values, $id, '' );
			$is_set = ! empty( $field['secret'] ) && is_scalar( $stored ) && '' !== (string) $stored;
			self::renderField( $d, $field, $value, $errors[ $id ] ?? '', $is_set, ! empty( $clear[ $id ] ) );
		}
		echo '</tbody></table>';
	}

	/**
	 * Render one field row. Every dynamic value is escaped for its context.
	 *
	 * @param ProductDescriptor $d     Product.
	 * @param array             $field Field.
	 * @param mixed             $value Value to show.
	 * @param string            $error  Error text.
	 * @param bool              $is_set A secret field whose secret is stored.
	 * @param bool              $clear  The "remove the stored secret" box is ticked.
	 * @return void
	 */
	private static function renderField( ProductDescriptor $d, array $field, $value, string $error, bool $is_set = false, bool $clear = false ): void {
		$type  = $field['type'] ?? 'text';
		$id    = $field['id'];
		$dom   = esc_attr( $d->prefix . 'f_' . preg_replace( '/[^a-z0-9_]/i', '_', $id ) );
		$name  = esc_attr( $d->prefix . 'settings[' . $id . ']' );
		$label = self::text( $field['label'] ?? null, $id );
		$desc  = ' aria-describedby="' . $dom . '-help ' . ( '' !== $error ? $dom . '-error' : '' ) . '"' . ( '' !== $error ? ' aria-invalid="true"' : '' );
		// A secret is never printed, whatever its field type.
		$value = is_scalar( $value ) && empty( $field['secret'] ) ? (string) $value : '';

		echo '<tr><th scope="row"><label for="' . $dom . '">' . esc_html( $label ) . '</label></th><td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $dom is escaped with esc_attr() above.
		switch ( $type ) {
			case 'textarea':
				echo '<textarea id="' . $dom . '" name="' . $name . '" rows="5" cols="50" class="large-text"' . $desc . '>' . esc_textarea( $value ) . '</textarea>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
				break;
			case 'checkbox':
				echo '<input type="hidden" name="' . $name . '" value="0" />'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '<input type="checkbox" id="' . $dom . '" name="' . $name . '" value="1"' . checked( ! empty( $value ), true, false ) . $desc . ' />'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				break;
			case 'select':
				$options = isset( $field['options'] ) ? ( is_callable( $field['options'] ) ? (array) call_user_func( $field['options'] ) : (array) $field['options'] ) : array();
				echo '<select id="' . $dom . '" name="' . $name . '"' . $desc . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				foreach ( $options as $opt_value => $opt_label ) {
					echo '<option value="' . esc_attr( (string) $opt_value ) . '"' . selected( $value, (string) $opt_value, false ) . '>' . esc_html( (string) $opt_label ) . '</option>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				}
				echo '</select>';
				break;
			default:
				$html_type = in_array( $type, array( 'number', 'url', 'email' ), true ) ? $type : 'text';
				if ( ! empty( $field['secret'] ) ) {
					$html_type = 'password';
				}
				$extra  = isset( $field['min'] ) ? ' min="' . esc_attr( (string) $field['min'] ) . '"' : '';
				$extra .= isset( $field['max'] ) ? ' max="' . esc_attr( (string) $field['max'] ) . '"' : '';
				// Without a step the browser accepts whole numbers only (and refuses a stored decimal).
				$extra .= 'number' === $html_type && ! empty( $field['float'] ) ? ' step="any"' : '';
				echo '<input type="' . esc_attr( $html_type ) . '" id="' . $dom . '" name="' . $name . '" value="' . esc_attr( $value ) . '" class="regular-text"' . $extra . $desc . ' />'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		if ( '' !== $error ) {
			echo '<p class="description" style="color:#b32d2e" id="' . $dom . '-error" role="alert">' . esc_html( $error ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		$help = self::text( $field['help'] ?? null );
		if ( $is_set ) {
			$help = trim( $help . ' ' . __( 'A secret is stored. Leave the field blank to keep it.', 'catalogrelay' ) );
			echo '<p><label><input type="checkbox" name="' . esc_attr( $d->prefix . 'settings_clear[' . $id . ']' ) . '" value="1"' . checked( $clear, true, false ) . ' /> ' . esc_html__( 'Remove the stored secret', 'catalogrelay' ) . '</label></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- checked() returns a fixed attribute.
		}
		echo '<p class="description" id="' . $dom . '-help">' . esc_html( $help ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</td></tr>';
	}

	/**
	 * Confirmation page for destructive impacts.
	 *
	 * @param ProductDescriptor $d     Product.
	 * @param array             $state State from handleSave().
	 * @return void
	 */
	private static function renderConfirm( ProductDescriptor $d, array $state ): void {
		echo '<div class="notice notice-warning" role="alert"><p><strong>' . esc_html__( 'Please confirm', 'catalogrelay' ) . '</strong></p><ul>';
		foreach ( $state['impacts'] as $message ) {
			echo '<li>' . esc_html( $message ) . '</li>';
		}
		echo '</ul></div>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::action( $d ) ) . '" />';
		wp_nonce_field( self::action( $d ) );
		echo '<input type="hidden" name="' . esc_attr( $d->prefix . 'confirm' ) . '" value="' . esc_attr( $state['token'] ) . '" />';
		$fields = SettingsStore::fields( $d );
		foreach ( (array) ( $state['input'] ?? array() ) as $id => $value ) {
			// Secrets are not repeated here (saveEntry() keeps a typed one server-side until the confirmation).
			if ( is_scalar( $value ) && empty( $fields[ $id ]['secret'] ) ) {
				echo '<input type="hidden" name="' . esc_attr( $d->prefix . 'settings[' . $id . ']' ) . '" value="' . esc_attr( (string) $value ) . '" />';
			}
		}
		foreach ( (array) ( $state['base'] ?? array() ) as $id => $fp ) {
			if ( is_string( $fp ) ) {
				echo '<input type="hidden" name="' . esc_attr( $d->prefix . 'settings_base[' . $id . ']' ) . '" value="' . esc_attr( $fp ) . '" />';
			}
		}
		foreach ( (array) ( $state['clear'] ?? array() ) as $id => $on ) {
			if ( ! empty( $on ) ) {
				echo '<input type="hidden" name="' . esc_attr( $d->prefix . 'settings_clear[' . $id . ']' ) . '" value="1" />';
			}
		}
		submit_button( __( 'Confirm and save', 'catalogrelay' ), 'primary', 'submit', false );
		echo ' <a class="button" href="' . esc_url( admin_url( 'admin.php?page=' . $d->slug ) ) . '">' . esc_html__( 'Cancel', 'catalogrelay' ) . '</a></form>';
	}

	/**
	 * Environment table, copy-to-clipboard text and settings export/import.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 */
	private static function renderTools( ProductDescriptor $d ): void {
		EnvCheck::renderTable( $d );
		echo '<h2>' . esc_html__( 'Export and import', 'catalogrelay' ) . '</h2>';
		$export = wp_nonce_url( admin_url( 'admin-post.php?action=' . $d->prefix . 'settings_export' ), $d->prefix . 'settings_export' );
		echo '<p><a class="button" href="' . esc_url( $export ) . '">' . esc_html__( 'Export settings (JSON)', 'catalogrelay' ) . '</a></p>';
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( $d->prefix . 'settings_import' ) . '" />';
		wp_nonce_field( $d->prefix . 'settings_import' );
		// axe "label" (critical): the file input needs an accessible name. Reuses the button's string so no .pot changes.
		echo '<label for="' . esc_attr( $d->prefix . 'settings_file' ) . '" class="screen-reader-text">' . esc_html__( 'Import settings', 'catalogrelay' ) . '</label>';
		echo '<input type="file" id="' . esc_attr( $d->prefix . 'settings_file' ) . '" name="settings_file" accept="application/json,.json" /> ';
		submit_button( __( 'Import settings', 'catalogrelay' ), 'secondary', 'submit', false );
		echo '</form>';
	}
}
