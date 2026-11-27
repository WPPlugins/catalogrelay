<?php
/**
 * Product and variation attributes (P09-FR-007).
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Pipeline;

/**
 * Builds WC_Product_Attribute objects from the Attribute N columns (name, value(s), visible, global, default), compares
 * attribute sets for the diff, and maps a variation's attribute columns to the parent's attributes.
 */
final class AttributeBuilder {

	/**
	 * Attributes given in the row (named ones only).
	 *
	 * @param RowContext $c Row.
	 * @return array<int,array>
	 */
	public static function given( RowContext $c ): array {
		return array_filter(
			$c->attrs,
			static function ( $a ) {
				return '' !== $a['name'];
			}
		);
	}

	/**
	 * Name an attribute is compared by: WooCommerce's taxonomy slug function, which a global attribute's taxonomy name is made
	 * with (so "Размер" and pa_размер compare equal; sanitize_title() alone would give the percent-encoded form).
	 *
	 * @param string $name Attribute name, or the taxonomy name without "pa_".
	 * @return string
	 */
	public static function cmp( string $name ): string {
		return strtolower( wc_sanitize_taxonomy_name( $name ) );
	}

	/**
	 * Slug (taxonomy name without "pa_") of the global attribute a cell names, resolved as WooCommerce's importer resolves it
	 * (its exporter writes the attribute's label): the attribute whose label is the cell, else wc_sanitize_taxonomy_name() of
	 * the cell; an attribute whose label differs only in case is taken before a new one is created.
	 *
	 * @param string $name Attribute name or label.
	 * @return string
	 */
	public static function globalSlug( string $name ): string {
		$slug  = wc_sanitize_taxonomy_name( $name );
		$plain = TermResolver::plain( $name );
		$ci    = '';
		$found = false;
		foreach ( wc_get_attribute_taxonomies() as $t ) {
			$label = TermResolver::plain( (string) $t->attribute_label );
			if ( $label === $plain ) {
				return (string) $t->attribute_name;
			}
			$found = $found || (string) $t->attribute_name === $slug;
			if ( '' === $ci && strtolower( $label ) === strtolower( $plain ) ) {
				$ci = (string) $t->attribute_name;
			}
		}
		return $found || '' === $ci ? $slug : $ci;
	}

	/**
	 * Comparable name of a row's attribute: a global one by the slug it resolves to.
	 *
	 * @param array $a Attribute {name, global?}.
	 * @return string
	 */
	private static function rowKey( array $a ): string {
		return empty( $a['global'] ) ? self::cmp( (string) $a['name'] ) : self::cmp( self::globalSlug( (string) $a['name'] ) );
	}

	/**
	 * A value as compared: lower case, HTML entities decoded (WordPress stores term names escaped, wc_clean() escapes a "<").
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private static function norm( string $value ): string {
		return strtolower( TermResolver::plain( $value ) );
	}

	/**
	 * Canonical text of the attributes the row asks for.
	 *
	 * @param RowContext $c Row.
	 * @return string
	 */
	public static function desiredSignature( RowContext $c ): string {
		return self::signatureOf( self::given( $c ) );
	}

	/**
	 * Canonical text of a list of attributes.
	 *
	 * @param array[] $attrs Attributes: {name, values, global?}.
	 * @return string
	 */
	public static function signatureOf( array $attrs ): string {
		$parts = array();
		foreach ( $attrs as $a ) {
			$values = array_map( 'strval', (array) $a['values'] );
			if ( ! empty( $a['global'] ) ) {
				$taxonomy = wc_attribute_taxonomy_name( self::globalSlug( (string) $a['name'] ) );
				foreach ( $values as $i => $value ) {
					$values[ $i ] = TermResolver::nameOf( $value, $taxonomy ); // A slug cell names its term.
				}
			}
			$opts = array_map( array( __CLASS__, 'norm' ), $values );
			sort( $opts );
			$parts[ self::rowKey( $a ) ] = implode( '|', $opts );
		}
		ksort( $parts );
		$out = array();
		foreach ( $parts as $k => $v ) {
			$out[] = $k . '=' . $v;
		}
		return implode( ';', $out );
	}

	/**
	 * Canonical text of a product's attributes.
	 *
	 * @param \WC_Product $p Product.
	 * @return string
	 */
	public static function currentSignature( \WC_Product $p ): string {
		$parts = array();
		foreach ( $p->get_attributes( 'edit' ) as $attr ) {
			if ( ! $attr instanceof \WC_Product_Attribute ) {
				continue;
			}
			$name = $attr->is_taxonomy() ? (string) preg_replace( '/^pa_/', '', (string) $attr->get_name() ) : (string) $attr->get_name();
			$opts = array();
			if ( $attr->is_taxonomy() ) {
				foreach ( (array) $attr->get_terms() as $term ) {
					$opts[] = self::norm( (string) $term->name );
				}
			} else {
				$opts = array_map( array( __CLASS__, 'norm' ), array_map( 'strval', (array) $attr->get_options() ) );
			}
			sort( $opts );
			$parts[ self::cmp( $name ) ] = implode( '|', $opts );
		}
		ksort( $parts );
		$out = array();
		foreach ( $parts as $k => $v ) {
			$out[] = $k . '=' . $v;
		}
		return implode( ';', $out );
	}

	/**
	 * Attribute objects for a product row. On a variable product an attribute is used for variations when the product's
	 * attribute of that name already is, or when the row gives it a default; a variation row of a parent attribute that is
	 * not makes it one (forVariation()), as WooCommerce's importer does.
	 *
	 * @param RowContext       $c        Row.
	 * @param bool             $variable Whether the attributes may drive variations.
	 * @param \WC_Product|null $existing Product being updated (its attributes' variation flags are kept).
	 * @return \WC_Product_Attribute[]
	 * @throws \WC_Data_Exception When a global attribute or a term cannot be created.
	 */
	public static function build( RowContext $c, bool $variable, ?\WC_Product $existing = null ): array {
		$was = array();
		foreach ( $existing ? self::parentMap( $existing ) : array() as $cmp => $info ) {
			$was[ $cmp ] = $info['variation'];
		}
		$out = array();
		$pos = 0;
		foreach ( self::given( $c ) as $a ) {
			$attr = new \WC_Product_Attribute();
			if ( ! empty( $a['global'] ) ) {
				$taxonomy = self::ensureTaxonomy( $a['name'] );
				$ids      = array();
				foreach ( $a['values'] as $value ) {
					$ids[] = TermResolver::termId( (string) $value, $taxonomy );
				}
				$attr->set_id( (int) wc_attribute_taxonomy_id_by_name( $taxonomy ) );
				$attr->set_name( $taxonomy );
				$attr->set_options( array_values( array_unique( $ids ) ) );
			} else {
				$attr->set_id( 0 );
				$attr->set_name( $a['name'] );
				$attr->set_options( $a['values'] );
			}
			$attr->set_position( $pos++ );
			$attr->set_visible( null === $a['visible'] ? true : (bool) $a['visible'] );
			$attr->set_variation( $variable && ( ! empty( $was[ self::rowKey( $a ) ] ) || '' !== self::defaultOf( $a ) ) );
			$out[] = $attr;
		}
		return $out;
	}

	/**
	 * The default value of an attribute when it is one of the attribute's values (WooCommerce ignores any other), else ''.
	 *
	 * @param array $a Attribute.
	 * @return string
	 */
	private static function defaultOf( array $a ): string {
		$d = TermResolver::plain( (string) ( $a['default'] ?? '' ) );
		foreach ( '' === $d ? array() : (array) $a['values'] as $v ) {
			if ( TermResolver::plain( (string) $v ) === $d ) {
				return (string) $v;
			}
		}
		return '';
	}

	/**
	 * Default attributes ("Attribute N default") of a variable product row, keyed as WooCommerce reads them
	 * (sanitize_title() of the attribute or taxonomy name; a global value is its term's slug), or null when the row names no
	 * default: the product's defaults are then left as they are.
	 *
	 * @param RowContext $c Row.
	 * @return array<string,string>|null
	 */
	public static function defaults( RowContext $c ): ?array {
		$out = array();
		$any = false;
		foreach ( self::given( $c ) as $a ) {
			if ( '' === (string) ( $a['default'] ?? '' ) ) {
				continue;
			}
			$any = true;
			$d   = self::defaultOf( $a );
			if ( '' === $d ) {
				continue;
			}
			if ( empty( $a['global'] ) ) {
				$out[ sanitize_title( (string) $a['name'] ) ] = $d;
				continue;
			}
			$taxonomy    = wc_attribute_taxonomy_name( self::globalSlug( (string) $a['name'] ) );
			$id          = TermResolver::find( $d, $taxonomy );
			$term        = $id > 0 ? get_term( $id, $taxonomy ) : null;
			$key         = sanitize_title( $taxonomy );
			$out[ $key ] = $term instanceof \WP_Term ? (string) $term->slug : sanitize_title( $d );
		}
		return $any ? $out : null;
	}

	/**
	 * Canonical text of default attributes.
	 *
	 * @param array $defaults Key => value.
	 * @return string
	 */
	public static function defaultsSignature( array $defaults ): string {
		ksort( $defaults );
		$out = array();
		foreach ( $defaults as $k => $v ) {
			$out[] = $k . '=' . $v;
		}
		return implode( ';', $out );
	}

	/**
	 * Field of the first global attribute of a row that does not exist and that WooCommerce refuses to create (a reserved
	 * name or a slug over its length limit), '' when there is none. The row fails in the preview and in the import alike
	 * instead of getting a local attribute.
	 *
	 * @param RowContext $c Row.
	 * @return string Field key attr:N:name.
	 */
	public static function invalidGlobal( RowContext $c ): string {
		$max = function_exists( 'wc_get_attribute_slug_max_byte_length' ) ? (int) wc_get_attribute_slug_max_byte_length() : 28;
		foreach ( self::given( $c ) as $n => $a ) {
			if ( empty( $a['global'] ) ) {
				continue;
			}
			$slug = self::globalSlug( (string) $a['name'] );
			if ( '' !== $slug && wc_attribute_taxonomy_id_by_name( $slug ) ) {
				continue;
			}
			if ( '' === $slug || strlen( $slug ) > $max || wc_check_if_attribute_name_is_reserved( $slug ) ) {
				return 'attr:' . $n . ':name';
			}
		}
		return '';
	}

	/**
	 * Taxonomy name of a global attribute, creating the attribute when it does not exist.
	 *
	 * @param string $name Attribute name or label.
	 * @return string Taxonomy (pa_x).
	 * @throws \WC_Data_Exception When the attribute cannot be created.
	 */
	private static function ensureTaxonomy( string $name ): string {
		$slug     = self::globalSlug( $name );
		$taxonomy = wc_attribute_taxonomy_name( $slug );
		if ( ! wc_attribute_taxonomy_id_by_name( $taxonomy ) ) {
			$id = wc_create_attribute(
				array(
					'name'         => $name,
					'slug'         => $slug,
					'type'         => 'select',
					'order_by'     => 'menu_order',
					'has_archives' => false,
				)
			);
			if ( is_wp_error( $id ) ) {
				throw new \WC_Data_Exception( 'catalogrelay_attribute_failed', $id->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the message is returned as JSON or escaped on render, never echoed raw.
			}
		}
		if ( ! taxonomy_exists( $taxonomy ) ) {
			register_taxonomy( $taxonomy, array( 'product' ), array( 'hierarchical' => false ) ); // Created here or by another process.
		}
		return $taxonomy;
	}

	/**
	 * Parent attributes by comparable name: cmp => {attr: WC_Product_Attribute, key: variation key (WooCommerce's
	 * sanitize_title() of the attribute name, as its importer and data store use), taxonomy: bool, tax: taxonomy name or '',
	 * variation: whether it is used for variations}.
	 *
	 * @param \WC_Product $parent Parent product.
	 * @return array<string,array>
	 */
	public static function parentMap( \WC_Product $parent ): array {
		$map = array();
		foreach ( $parent->get_attributes( 'edit' ) as $attr ) {
			if ( ! $attr instanceof \WC_Product_Attribute ) {
				continue;
			}
			$tax         = $attr->is_taxonomy();
			$name        = (string) $attr->get_name();
			$cmp         = self::cmp( $tax ? (string) preg_replace( '/^pa_/', '', $name ) : $name );
			$map[ $cmp ] = array(
				'attr'      => $attr,
				'key'       => sanitize_title( $name ),
				'taxonomy'  => $tax,
				'tax'       => $tax ? $name : '',
				'variation' => (bool) $attr->get_variation(),
			);
		}
		return $map;
	}

	/**
	 * Option names of a parent's attributes (parentMap() plus options: term names of a global attribute).
	 *
	 * @param \WC_Product $parent Parent product.
	 * @return array<string,array>
	 */
	private static function optionMap( \WC_Product $parent ): array {
		$map = self::parentMap( $parent );
		foreach ( $map as $cmp => $info ) {
			$map[ $cmp ]['options'] = $info['taxonomy']
				? array_map( 'strval', wp_list_pluck( (array) $info['attr']->get_terms(), 'name' ) )
				: array_map( 'strval', (array) $info['attr']->get_options() );
		}
		return $map;
	}

	/**
	 * The attributes a parent will have after a row of the file sets them (build() of that row), from the scan: the parent
	 * is created by the file, or an earlier row of the file replaces an existing parent's attributes (dry run only).
	 *
	 * @param array $scan {names: string[], values: cmp => string[], global: cmp => bool}.
	 * @return array<string,array>
	 */
	private static function scanMap( array $scan ): array {
		$map = array();
		foreach ( (array) $scan['names'] as $name ) {
			$cmp         = self::cmp( (string) $name );
			$global      = ! empty( $scan['global'][ $cmp ] );
			$slug        = $global ? self::globalSlug( (string) $name ) : '';
			$tax         = $global ? wc_attribute_taxonomy_name( $slug ) : '';
			$key         = $global ? self::cmp( $slug ) : $cmp;
			$options     = array_map( 'strval', (array) ( $scan['values'][ $cmp ] ?? array() ) );
			foreach ( $global ? $options : array() as $i => $option ) {
				$options[ $i ] = TermResolver::nameOf( $option, $tax ); // The term the row's import finds (a slug cell names its term).
			}
			$map[ $key ] = array(
				'key'       => sanitize_title( $global ? $tax : (string) $name ),
				'taxonomy'  => $global,
				'tax'       => $tax,
				'variation' => true, // Not known before the row is written: no change of the flag is announced.
				'options'   => $options,
			);
		}
		return $map;
	}

	/**
	 * Key in a parent map of the attribute a variation cell names: the global attribute it resolves to (by label), else the
	 * attribute of that name; '' when the parent has neither.
	 *
	 * @param array  $map  parentMap(), optionMap() or scanMap().
	 * @param string $name Attribute name in the cell.
	 * @return string
	 */
	private static function mapKey( array $map, string $name ): string {
		$global = self::cmp( self::globalSlug( $name ) );
		if ( isset( $map[ $global ] ) && $map[ $global ]['taxonomy'] ) {
			return $global;
		}
		$cmp = self::cmp( $name );
		return isset( $map[ $cmp ] ) ? $cmp : '';
	}

	/**
	 * Check a variation row against the parent and compute the attribute values to store.
	 *
	 * @param RowContext       $c      Row.
	 * @param \WC_Product|null $parent Real parent, or null for a parent the file creates (dry run).
	 * @param array|null       $scan   Attributes a row of the file gives the parent (see scanMap()); they take precedence.
	 * @return array {error: string, detail: string, values: key=>value, add: name=>string[], flag: names of parent attributes
	 *               to use for variations}
	 */
	public static function forVariation( RowContext $c, ?\WC_Product $parent, ?array $scan = null ): array {
		$res   = array(
			'error'  => '',
			'detail' => '',
			'values' => array(),
			'add'    => array(),
			'flag'   => array(),
		);
		$given = self::given( $c );
		if ( ! $given || ( null === $scan && null === $parent ) ) {
			return $res;
		}
		$map = null !== $scan ? self::scanMap( $scan ) : self::optionMap( $parent );
		foreach ( $given as $a ) {
			$cmp = self::mapKey( $map, (string) $a['name'] );
			if ( '' === $cmp ) {
				$res['error']  = 'attribute_mismatch';
				$res['detail'] = 'parent: ' . implode( ', ', array_keys( $map ) ); // Attribute keys, never cell text.
				return $res;
			}
			$info = $map[ $cmp ];
			if ( ! $info['variation'] ) {
				$res['flag'][] = (string) $a['name']; // As WooCommerce's importer: the parent attribute a variation uses drives variations.
			}
			$value = (string) ( $a['values'][0] ?? '' );
			if ( '' === $value ) {
				$res['values'][ $info['key'] ] = '';
				continue;
			}
			$id    = 0;
			$name  = $info['taxonomy'] ? TermResolver::nameOf( $value, $info['tax'], 0, $id ) : $value; // A slug cell names its term.
			$found = null;
			foreach ( $info['options'] as $o ) {
				if ( self::norm( (string) $o ) === self::norm( $name ) ) {
					$found = (string) $o;
				}
			}
			$stored = null === $found ? $value : $found;
			if ( $info['taxonomy'] ) {
				$term   = $id > 0 ? get_term( $id, $info['tax'] ) : null;
				$stored = $term instanceof \WP_Term ? (string) $term->slug : sanitize_title( $value );
			}
			$res['values'][ $info['key'] ] = $stored;
			if ( null === $found ) {
				$res['add'][ $a['name'] ][] = $value;
			}
		}
		return $res;
	}

	/**
	 * Variation values with the slugs of the terms a row adds to its parent (found or created now: a new term's slug can
	 * differ from sanitize_title() of its name, e.g. "xl-2" next to "XL").
	 *
	 * @param \WC_Product $parent Parent.
	 * @param array       $add    Attribute name => values the row adds.
	 * @param array       $values Variation values: key => value.
	 * @return array
	 * @throws \WC_Data_Exception When a term cannot be created.
	 */
	public static function variationValues( \WC_Product $parent, array $add, array $values ): array {
		$map = self::parentMap( $parent );
		foreach ( $add as $name => $vals ) {
			$cmp = self::mapKey( $map, (string) $name );
			if ( '' === $cmp || ! $map[ $cmp ]['taxonomy'] || ! isset( $values[ $map[ $cmp ]['key'] ] ) || ! $vals ) {
				continue;
			}
			$tax  = $map[ $cmp ]['tax'];
			$term = get_term( TermResolver::termId( (string) reset( $vals ), $tax ), $tax );
			if ( $term instanceof \WP_Term ) {
				$values[ $map[ $cmp ]['key'] ] = (string) $term->slug;
			}
		}
		return $values;
	}

	/**
	 * Append new option values to the parent's attributes and make the attributes a variation uses variation attributes.
	 *
	 * @param \WC_Product $parent Parent.
	 * @param array       $add    Attribute name => values.
	 * @param string[]    $flag   Names of attributes to use for variations.
	 * @return void
	 * @throws \WC_Data_Exception When a term cannot be created.
	 */
	public static function addOptions( \WC_Product $parent, array $add, array $flag = array() ): void {
		$map   = self::parentMap( $parent );
		$attrs = $parent->get_attributes( 'edit' );
		$flag  = array_map( 'strval', $flag );
		foreach ( array_unique( array_merge( array_map( 'strval', array_keys( $add ) ), $flag ) ) as $name ) {
			$cmp = self::mapKey( $map, $name );
			if ( '' === $cmp ) {
				continue;
			}
			$info   = $map[ $cmp ];
			$attr   = clone ( isset( $attrs[ $info['key'] ] ) ? $attrs[ $info['key'] ] : $info['attr'] ); // A modified copy: WooCommerce only saves props whose value changed, and a mutated shared object looks unchanged.
			$values = (array) ( $add[ $name ] ?? array() );
			if ( $values && $info['taxonomy'] ) {
				$ids = (array) $attr->get_options();
				foreach ( $values as $value ) {
					$ids[] = TermResolver::termId( (string) $value, $info['tax'] );
				}
				$attr->set_options( array_values( array_unique( array_map( 'intval', $ids ) ) ) );
			} elseif ( $values ) {
				$attr->set_options( array_values( array_unique( array_merge( (array) $attr->get_options(), $values ) ) ) );
			}
			if ( in_array( $name, $flag, true ) ) {
				$attr->set_variation( true );
			}
			$attrs[ $info['key'] ] = $attr;
		}
		$parent->set_attributes( $attrs );
		$parent->save();
	}
}
