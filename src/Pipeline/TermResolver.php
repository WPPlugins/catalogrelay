<?php
/**
 * Category, tag and shipping class lookup with creation (P09-FR-007).
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Pipeline;

/**
 * Terms are found by their name (never by a slug they merely share with another name). find() only looks up and may be used by
 * the dry run; the other methods create missing terms and are used by the real import only.
 */
final class TermResolver {

	/**
	 * Cache taxonomy:parent:lower-case name => term id. Emptied at the end of every chunk (Plugin), so a long-lived worker
	 * neither keeps ids of terms deleted meanwhile nor grows it without bound.
	 *
	 * @var array<string,int>
	 */
	private static $cache = array();

	/**
	 * Category ids for "A > B" paths, creating missing levels.
	 *
	 * @param string[] $paths Paths.
	 * @return int[]
	 * @throws \WC_Data_Exception When a term cannot be created.
	 */
	public static function categoryIds( array $paths ): array {
		$ids = array();
		foreach ( $paths as $path ) {
			$parent = 0;
			foreach ( array_map( 'trim', explode( '>', $path ) ) as $name ) {
				if ( '' === $name ) {
					continue;
				}
				$parent = self::termId( $name, 'product_cat', $parent );
			}
			if ( $parent > 0 ) {
				$ids[] = $parent;
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Tag ids.
	 *
	 * @param string[] $names Names.
	 * @return int[]
	 * @throws \WC_Data_Exception When a term cannot be created.
	 */
	public static function tagIds( array $names ): array {
		$ids = array();
		foreach ( $names as $name ) {
			$ids[] = self::termId( $name, 'product_tag', 0 );
		}
		return array_values( array_filter( array_unique( $ids ) ) );
	}

	/**
	 * Shipping class of a cell: an existing class by slug, then by name (the planner and the import look it up alike).
	 *
	 * @param string $value Slug or name.
	 * @return \WP_Term|null
	 */
	public static function shippingClass( string $value ): ?\WP_Term {
		$value = trim( $value );
		if ( '' === $value ) {
			return null;
		}
		$term = get_term_by( 'slug', sanitize_title( $value ), 'product_shipping_class' );
		if ( ! $term ) {
			$term = get_term_by( 'name', $value, 'product_shipping_class' );
		}
		return $term instanceof \WP_Term ? $term : null;
	}

	/**
	 * Shipping class id (slug or name), creating a missing class.
	 *
	 * @param string $value Slug or name.
	 * @return int
	 * @throws \WC_Data_Exception When the class cannot be created.
	 */
	public static function shippingClassId( string $value ): int {
		$value = trim( $value );
		if ( '' === $value ) {
			return 0;
		}
		$term = self::shippingClass( $value );
		return $term ? (int) $term->term_id : self::termId( $value, 'product_shipping_class', 0 );
	}

	/**
	 * Find or create a term.
	 *
	 * @param string $name     Name.
	 * @param string $taxonomy Taxonomy.
	 * @param int    $parent   Parent term id (hierarchical taxonomies).
	 * @return int
	 * @throws \WC_Data_Exception When the term cannot be created.
	 */
	public static function termId( string $name, string $taxonomy, int $parent = 0 ): int {
		$key = $taxonomy . ':' . $parent . ':' . strtolower( $name );
		if ( isset( self::$cache[ $key ] ) ) {
			return self::$cache[ $key ];
		}
		$id = self::lookup( $name, $taxonomy, $parent );
		if ( $id < 1 ) {
			$res = wp_insert_term( $name, $taxonomy, array( 'parent' => $parent ) );
			if ( is_wp_error( $res ) ) {
				if ( 'term_exists' !== $res->get_error_code() || ! $res->get_error_data() ) {
					throw new \WC_Data_Exception( 'catalogrelay_term_failed', $res->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the message is returned as JSON or escaped on render, never echoed raw.
				}
				$id = (int) $res->get_error_data();
			} else {
				$id = (int) $res['term_id'];
				if ( $parent > 0 ) {
					BulkMode::treeChanged( $taxonomy );
				}
			}
		}
		self::$cache[ $key ] = $id;
		return $id;
	}

	/**
	 * Existing term of a name, without creating it (0 = none).
	 *
	 * @param string $name     Name.
	 * @param string $taxonomy Taxonomy.
	 * @param int    $parent   Parent term id (hierarchical taxonomies).
	 * @return int
	 */
	public static function find( string $name, string $taxonomy, int $parent = 0 ): int {
		$key = $taxonomy . ':' . $parent . ':' . strtolower( $name );
		if ( isset( self::$cache[ $key ] ) ) {
			return self::$cache[ $key ];
		}
		$id = self::lookup( $name, $taxonomy, $parent );
		if ( $id > 0 ) {
			self::$cache[ $key ] = $id; // Found terms only: the dry run creates none, the import may create it later.
		}
		return $id;
	}

	/**
	 * The term whose name is the given one, compared as wp_insert_term() compares names (case-insensitive, as stored); else,
	 * when the cell is itself a slug (sanitize_title() leaves it as it is, e.g. "t-shirts"), the term with exactly that slug.
	 * Not term_exists(): it takes any term whose slug the cell sanitizes to first, so "XL+" found "XL", "C++" found "C" and
	 * "T-Shirts" found "T Shirts".
	 *
	 * @param string $name     Name.
	 * @param string $taxonomy Taxonomy.
	 * @param int    $parent   Parent term id (hierarchical taxonomies).
	 * @return int Term id, 0 when none.
	 */
	private static function lookup( string $name, string $taxonomy, int $parent ): int {
		if ( '' === trim( $name ) ) {
			return 0;
		}
		$args = array(
			'taxonomy'               => $taxonomy,
			'name'                   => $name,
			'hide_empty'             => false,
			'update_term_meta_cache' => false,
			'orderby'                => 'term_id',
			'order'                  => 'ASC',
		);
		if ( is_taxonomy_hierarchical( $taxonomy ) ) {
			$args['parent'] = $parent;
		}
		if ( ! empty( $GLOBALS['_wp_suspend_cache_invalidation'] ) ) {
			$args['cache_results'] = false; // Bulk mode: a cached "no such term" would outlive a term created meanwhile.
		}
		$terms = get_terms( $args );
		$want  = strtolower( self::plain( wp_unslash( (string) sanitize_term_field( 'name', $name, 0, $taxonomy, 'db' ) ) ) ); // As wp_insert_term() stores it.
		foreach ( is_array( $terms ) ? $terms : array() as $t ) {
			if ( $t instanceof \WP_Term && strtolower( self::plain( $t->name ) ) === $want ) {
				return (int) $t->term_id;
			}
		}
		if ( sanitize_title( $name ) !== $name ) {
			return 0;
		}
		unset( $args['name'] );
		$args['slug']   = $name;
		$args['number'] = 1;
		$terms          = get_terms( $args );
		return is_array( $terms ) && isset( $terms[0] ) && $terms[0] instanceof \WP_Term ? (int) $terms[0]->term_id : 0;
	}

	/**
	 * Name of the existing term a cell finds (by name, or by its slug when the cell is a slug), as text; the cell itself when
	 * there is none. The planner compares this with the product's term names, so a slug cell is unchanged.
	 *
	 * @param string $value    Cell.
	 * @param string $taxonomy Taxonomy.
	 * @param int    $parent   Parent term id (hierarchical taxonomies).
	 * @param int    $id       Found term id (0 = none).
	 * @return string
	 */
	public static function nameOf( string $value, string $taxonomy, int $parent = 0, int &$id = 0 ): string {
		$id   = self::find( $value, $taxonomy, $parent );
		$term = $id > 0 ? get_term( $id, $taxonomy ) : null;
		if ( ! $term instanceof \WP_Term ) {
			$id = 0;
			return $value;
		}
		return self::plain( (string) $term->name );
	}

	/**
	 * "A > B" category paths with each level that exists named as its term (see nameOf()).
	 *
	 * @param string[] $paths Paths.
	 * @return string[]
	 */
	public static function categoryNames( array $paths ): array {
		$out = array();
		foreach ( $paths as $path ) {
			$parent = 0;
			$names  = array();
			foreach ( array_map( 'trim', explode( '>', $path ) ) as $name ) {
				if ( '' === $name ) {
					continue;
				}
				$id      = 0;
				$names[] = $parent >= 0 ? self::nameOf( $name, 'product_cat', $parent, $id ) : $name;
				$parent  = $id > 0 ? $id : -1; // Below a level that does not exist yet nothing exists either.
			}
			$out[] = implode( ' > ', $names );
		}
		return $out;
	}

	/**
	 * A term name as text: WordPress stores names HTML-escaped ("Black &amp; White").
	 *
	 * @param string $name Stored name.
	 * @return string
	 */
	public static function plain( string $name ): string {
		return wp_specialchars_decode( $name, ENT_QUOTES );
	}

	/**
	 * Forget cached ids (end of a chunk, tests).
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$cache = array();
	}
}
