<?php
/**
 * Module contract.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Loader;

/**
 * A loadable library module (log, jobs, ...). Implementations must be cheap to construct;
 * all work happens in boot(), which the Container calls at plugins_loaded priority 10.
 */
interface ModuleInterface {

	/**
	 * Module id as used in ProductDescriptor::$modules.
	 *
	 * @return string
	 */
	public function id(): string;

	/**
	 * Register hooks for the current request context (keep the front end minimal).
	 *
	 * @param ProductDescriptor $d Product.
	 * @return void
	 */
	public function boot( ProductDescriptor $d ): void;

	/**
	 * Menu items contributed to the registry entry: list of {slug,title,capability,render}.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return array
	 */
	public function menuItems( ProductDescriptor $d ): array;

	/**
	 * Site Health tests contributed to the registry entry: list of {id,label,callback}.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return array
	 */
	public function healthTests( ProductDescriptor $d ): array;

	/**
	 * WP-Cron events owned by the module: full hook name => recurrence ("daily", ...) or "" for on-demand single events.
	 * Every key is published through rotosix_core_maintenance_hooks; non-empty recurrences are scheduled on activation.
	 *
	 * @param ProductDescriptor $d Product.
	 * @return array
	 */
	public function cronEvents( ProductDescriptor $d ): array;
}
