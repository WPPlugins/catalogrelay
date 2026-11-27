<?php
/**
 * Version negotiation among plugins embedding different library copies.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Loader;

/**
 * Elects, per library major version, the one plugin that renders the shared singleton containers
 * (parent menu, Site Health group). Deterministic: every plugin computes the same result.
 */
final class Negotiator {

	/**
	 * Group registry entries by library major version and pick winners (pure).
	 *
	 * Highest version wins a group; equal versions are decided by the lexicographically smallest plugin_id.
	 * The highest major gets the menu slug "rotosix", others "rotosix-m{major}".
	 *
	 * @param array $entries Normalised registry entries.
	 * @return array<int,array> Groups ordered by descending major: {major, slug, winner (plugin_id), entries[]}.
	 */
	public static function groups( array $entries ): array {
		$by_major = array();
		foreach ( $entries as $entry ) {
			$major                = (int) $entry['core_version'];
			$by_major[ $major ][] = $entry;
		}
		krsort( $by_major );
		$groups = array();
		foreach ( $by_major as $major => $list ) {
			usort(
				$list,
				static function ( $a, $b ) {
					$cmp = version_compare( (string) $b['core_version'], (string) $a['core_version'] );
					return 0 !== $cmp ? $cmp : strcmp( (string) $a['plugin_id'], (string) $b['plugin_id'] );
				}
			);
			$groups[] = array(
				'major'   => (int) $major,
				'slug'    => empty( $groups ) ? 'rotosix' : 'rotosix-m' . $major,
				'winner'  => (string) $list[0]['plugin_id'],
				'entries' => $list,
			);
		}
		return $groups;
	}

	/**
	 * The group a plugin wins, or null when it is not a winner.
	 *
	 * @param string $plugin_id Plugin id of the calling copy.
	 * @param array  $entries   Normalised registry entries.
	 * @return array|null Group plus "multi_major" (bool) and "is_top" (bool).
	 */
	public static function wonGroup( string $plugin_id, array $entries ): ?array {
		$groups = self::groups( $entries );
		foreach ( $groups as $i => $group ) {
			if ( $group['winner'] === $plugin_id ) {
				$group['multi_major'] = count( $groups ) > 1;
				$group['is_top']      = 0 === $i;
				return $group;
			}
		}
		return null;
	}

	/**
	 * init priority 1: render the singleton containers when this plugin won its group.
	 *
	 * @param string $plugin_id Plugin id of the calling copy.
	 * @return array|null The won group (for tests), null when the copy lost.
	 */
	public static function run( string $plugin_id ): ?array {
		$group = self::wonGroup( $plugin_id, Registry::all() );
		if ( null === $group ) {
			return null;
		}
		MenuHost::hook( $group );
		SiteHealth::hook( $group );
		return $group;
	}
}
