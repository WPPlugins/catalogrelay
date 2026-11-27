<?php
/**
 * Product descriptor.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Loader;

use Rotosix\CatalogRelay\Vendor\Core\Exception\InvalidArgument;
use Rotosix\CatalogRelay\Vendor\Core\Log\LogPolicy;

/**
 * Declarative description of a product (plugin) that embeds the core.
 *
 * Built at plugins_loaded priority 1 and handed to Bootstrap::register().
 * Labels and titles that need translation must be callables evaluated lazily
 * (translation functions must not run before init).
 */
final class ProductDescriptor {

	/**
	 * Plugin id, e.g. "catalogrelay".
	 *
	 * @var string
	 */
	public $id = '';

	/**
	 * Product prefix including the trailing underscore, e.g. "catalogrelay_".
	 *
	 * @var string
	 */
	public $prefix = '';

	/**
	 * Product name in the library's labels (Site Health, log menu), e.g. "CatalogRelay". Empty: the id, capitalised.
	 *
	 * @var string
	 */
	public $name = '';

	/**
	 * Slug used for admin menu pages and REST namespace.
	 *
	 * @var string
	 */
	public $slug = '';

	/**
	 * Product text domain (the library source uses the literal rotosix-core, rewritten at build).
	 *
	 * @var string
	 */
	public $textDomain = '';

	/**
	 * Absolute path of the plugin main file.
	 *
	 * @var string
	 */
	public $file = '';

	/**
	 * Product version.
	 *
	 * @var string
	 */
	public $version = '0.0.0';

	/**
	 * Library version of this copy.
	 *
	 * @var string
	 */
	public $coreVersion = Version::CORE;

	/**
	 * Capability required for every admin entry point.
	 *
	 * @var string
	 */
	public $capability = 'manage_options';

	/**
	 * Declared modules (dependency closure is added automatically).
	 *
	 * @var string[]
	 */
	public $modules = array( 'settings', 'log', 'compat', 'lifecycle' );

	/**
	 * Uninstall default when the setting has no stored value: keep|delete.
	 *
	 * @var string
	 */
	public $uninstallDefault = 'keep';

	/**
	 * Dot path inside the settings option, boolean, true = delete data on uninstall.
	 *
	 * @var string
	 */
	public $uninstallKey = 'uninstall_delete';

	/**
	 * Uninstall manifest: tables[], options_like[], meta{post[],term[],order[],order_item[]}, as_groups[], dirs_always[], dirs_on_delete[].
	 *
	 * @var array
	 */
	public $uninstall = array();

	/**
	 * Days jobs rows are kept after reaching a terminal state (part B).
	 *
	 * @var int
	 */
	public $jobRetentionDays = 30;

	/**
	 * Days ledger snapshots are kept by default, 1-90 (batches may override with expires_at).
	 *
	 * @var int
	 */
	public $ledgerRetentionDays = 7;

	/**
	 * Per-site ledger snapshot quota in bytes (default 200 MB).
	 *
	 * @var int
	 */
	public $ledgerQuotaBytes = 209715200;

	/**
	 * Per-site plan storage quota in bytes (default 50 MB).
	 *
	 * @var int
	 */
	public $planQuotaBytes = 52428800;

	/**
	 * Alert settings: email (dot path of the recipient setting), webhook_url, webhook_secret (dot paths in the settings option).
	 *
	 * @var array
	 */
	public $alerts = array(
		'email'          => 'alerts.email',
		'webhook_url'    => 'alerts.webhook_url',
		'webhook_secret' => 'alerts.webhook_secret',
	);

	/**
	 * Result of Logger::configure().
	 *
	 * @var LogPolicy|null
	 */
	public $logPolicy = null;

	/**
	 * Extra menu items: list of {slug,title(callable|string),capability,render(callable)}. A string title is literal text.
	 *
	 * @var array
	 */
	public $menuItems = array();

	/**
	 * Extra Site Health tests: list of {id,label(callable|string),callback(callable)}. A string label is literal text.
	 *
	 * @var array
	 */
	public $healthTests = array();

	/**
	 * Whether the log module contributes an admin log page.
	 *
	 * @var bool
	 */
	public $logPage = true;

	/**
	 * Declarative settings (see SettingsShell).
	 *
	 * @var array
	 */
	public $settings = array();

	/**
	 * Environment requirements: php, wp, woo (minimums) and woo_required (bool), name.
	 *
	 * @var array
	 */
	public $requirements = array();

	/**
	 * WooCommerce compatibility declarations: hpos (bool), blocks (bool). A feature that is not listed is not declared
	 * at all: nothing is declared compatible by default (AC-011-1).
	 *
	 * @var array
	 */
	public $compat = array();

	/**
	 * PHP extensions the product needs.
	 *
	 * @var string[]
	 */
	public $requiredExtensions = array();

	/**
	 * Current application schema step (compared with {prefix}db_version.app).
	 *
	 * @var int
	 */
	public $appSchema = 0;

	/**
	 * Application migrations: step number => callable( ProductDescriptor ).
	 *
	 * @var array
	 */
	public $migrations = array();

	/**
	 * Build a descriptor from an associative array of property values.
	 *
	 * @param array $props Property name => value.
	 * @throws InvalidArgument On unknown property or malformed identity fields.
	 */
	public function __construct( array $props = array() ) {
		foreach ( $props as $key => $value ) {
			if ( ! property_exists( $this, $key ) ) {
				throw new InvalidArgument( sprintf( 'Unknown ProductDescriptor property "%s".', $key ) );
			}
			$this->$key = $value;
		}
		if ( ! preg_match( '/^[a-z][a-z0-9]*_$/', $this->prefix ) ) {
			throw new InvalidArgument( 'ProductDescriptor::$prefix must be lowercase alphanumerics ending in an underscore.' );
		}
		if ( '' === $this->id ) {
			$this->id = rtrim( $this->prefix, '_' );
		}
		if ( '' === $this->slug ) {
			$this->slug = $this->id;
		}
		if ( '' === $this->textDomain ) {
			$this->textDomain = $this->slug;
		}
		if ( ! in_array( $this->uninstallDefault, array( 'keep', 'delete' ), true ) ) {
			throw new InvalidArgument( 'ProductDescriptor::$uninstallDefault must be "keep" or "delete".' );
		}
		if ( $this->ledgerRetentionDays < 1 || $this->ledgerRetentionDays > 90 ) {
			throw new InvalidArgument( 'ProductDescriptor::$ledgerRetentionDays must be between 1 and 90.' );
		}
		$this->modules = Modules::resolve( $this->modules );
	}

	/**
	 * Whether a module is declared (after dependency closure).
	 *
	 * @param string $module Module id.
	 * @return bool
	 */
	public function hasModule( string $module ): bool {
		return in_array( $module, $this->modules, true );
	}

	/**
	 * Name shown in the library's labels.
	 *
	 * @return string
	 */
	public function displayName(): string {
		return '' !== $this->name ? $this->name : ucfirst( $this->id );
	}

	/**
	 * Log policy, falling back to library defaults.
	 *
	 * @return LogPolicy
	 */
	public function logPolicy(): LogPolicy {
		if ( null === $this->logPolicy ) {
			$this->logPolicy = new LogPolicy( array() );
		}
		return $this->logPolicy;
	}

	/**
	 * Settings option name.
	 *
	 * @return string
	 */
	public function settingsOption(): string {
		return $this->prefix . 'settings';
	}

	/**
	 * Plain-array config consumed by the self-contained UninstallRunner.
	 *
	 * @return array
	 */
	public function uninstallConfig(): array {
		return array(
			'id'                => $this->id,
			'prefix'            => $this->prefix,
			'modules'           => $this->modules,
			'log_table'         => $this->logPolicy()->table,
			'uninstall_default' => $this->uninstallDefault,
			'uninstall_key'     => $this->uninstallKey,
			'uninstall'         => $this->uninstall,
		);
	}
}
