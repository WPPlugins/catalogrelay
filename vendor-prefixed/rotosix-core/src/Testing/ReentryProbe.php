<?php
/**
 * Re-entry detection for job types (CORE-FR-003 contract).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Testing;

use Rotosix\CatalogRelay\Vendor\Core\Jobs\ItemRef;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\Job;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\JobTypeInterface;

/**
 * Calls processItem() twice for the same item and checks the observable effect is identical after the second call,
 * which is what the engine assumes when it replays a chunk after a crash.
 */
final class ReentryProbe {

	/**
	 * Run the probe.
	 *
	 * @param JobTypeInterface $type    Job type under test.
	 * @param Job              $job     Job.
	 * @param ItemRef          $item    Item.
	 * @param callable         $observe Returns the observable state (any comparable value) of the item's effect.
	 * @return array {ok:bool, first:mixed, second:mixed}
	 */
	public static function check( JobTypeInterface $type, Job $job, ItemRef $item, callable $observe ): array {
		$type->processItem( $job, $item );
		$first = call_user_func( $observe );
		$type->processItem( $job, $item );
		$second = call_user_func( $observe );
		return array(
			'ok'     => $first === $second,
			'first'  => $first,
			'second' => $second,
		);
	}
}
