<?php
/**
 * Reading, comparing and writing product fields through the WooCommerce CRUD objects.
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Pipeline;

use Rotosix\CatalogRelay\Ledger\ProductSnapshot;
use Rotosix\CatalogRelay\Ledger\StatusAdapter;
use Rotosix\CatalogRelay\Mapping\FieldRegistry;
use Rotosix\CatalogRelay\Mapping\FieldValue;

/**
 * One place that knows how each field is read (for the diff), normalized (for the comparison) and written (setters).
 * The dry run and the real import both go through current()/target(), so their results agree by construction.
 */
final class ProductFields {

	/**
	 * Fields that take part in change detection (everything else is structural or handled separately).
	 *
	 * @return string[]
	 */
	public static function diffable(): array {
		return array( 'sku', 'global_unique_id', 'name', 'status', 'featured', 'catalog_visibility', 'short_description', 'description', 'tax_status', 'tax_class', 'stock_status', 'stock_quantity', 'manage_stock', 'low_stock_amount', 'backorders', 'sold_individually', 'weight', 'length', 'width', 'height', 'reviews_allowed', 'purchase_note', 'sale_price', 'regular_price', 'categories', 'tags', 'shipping_class', 'product_url', 'button_text', 'menu_order', 'virtual', 'downloadable' );
	}

	/**
	 * Current value in comparable form; null when the field does not apply to the product.
	 *
	 * @param \WC_Product $p     Product.
	 * @param string      $field Field.
	 * @return string|null
	 */
	public static function current( \WC_Product $p, string $field ): ?string {
		switch ( $field ) {
			case 'sku':
				return (string) $p->get_sku( 'edit' );
			case 'global_unique_id':
				return (string) $p->get_global_unique_id( 'edit' );
			case 'name':
				return (string) $p->get_name( 'edit' );
			case 'status':
				return (string) $p->get_status( 'edit' );
			case 'featured':
				return $p->get_featured( 'edit' ) ? '1' : '0';
			case 'catalog_visibility':
				return (string) $p->get_catalog_visibility( 'edit' );
			case 'short_description':
				return (string) $p->get_short_description( 'edit' );
			case 'description':
				return (string) $p->get_description( 'edit' );
			case 'tax_status':
				return (string) $p->get_tax_status( 'edit' );
			case 'tax_class':
				return (string) $p->get_tax_class( 'edit' );
			case 'stock_status':
				return (string) $p->get_stock_status( 'edit' );
			case 'stock_quantity':
				return $p->get_manage_stock( 'edit' ) ? (string) (int) $p->get_stock_quantity( 'edit' ) : '';
			case 'manage_stock':
				return $p->get_manage_stock( 'edit' ) ? '1' : '0';
			case 'low_stock_amount':
				return (string) $p->get_low_stock_amount( 'edit' );
			case 'backorders':
				return (string) $p->get_backorders( 'edit' );
			case 'sold_individually':
				return $p->get_sold_individually( 'edit' ) ? '1' : '0';
			case 'weight':
			case 'length':
			case 'width':
			case 'height':
				return ProductSnapshot::dec( (string) $p->{'get_' . $field}( 'edit' ) );
			case 'reviews_allowed':
				return $p->get_reviews_allowed( 'edit' ) ? '1' : '0';
			case 'purchase_note':
				return (string) $p->get_purchase_note( 'edit' );
			case 'sale_price':
				return ProductSnapshot::dec( (string) $p->get_sale_price( 'edit' ) );
			case 'regular_price':
				return ProductSnapshot::dec( (string) $p->get_regular_price( 'edit' ) );
			case 'categories':
				return self::canonicalList( self::categoryPaths( (array) $p->get_category_ids( 'edit' ) ) );
			case 'tags':
				return self::canonicalList( self::termNames( (array) $p->get_tag_ids( 'edit' ), 'product_tag' ) );
			case 'shipping_class':
				// The product's own class: in the view context a variation without one shows its parent's.
				$term = get_term( (int) $p->get_shipping_class_id( 'edit' ), 'product_shipping_class' );
				return $term instanceof \WP_Term ? strtolower( (string) $term->slug ) : '';
			case 'product_url':
				return $p instanceof \WC_Product_External ? (string) $p->get_product_url( 'edit' ) : null;
			case 'button_text':
				return $p instanceof \WC_Product_External ? (string) $p->get_button_text( 'edit' ) : null;
			case 'menu_order':
				return (string) $p->get_menu_order( 'edit' );
			case 'virtual':
				return $p->get_virtual( 'edit' ) ? '1' : '0';
			case 'downloadable':
				return $p->get_downloadable( 'edit' ) ? '1' : '0';
		}
		return null;
	}

	/**
	 * Target value in comparable form.
	 *
	 * @param string     $field Field.
	 * @param FieldValue $v     Value.
	 * @return string
	 */
	public static function target( string $field, FieldValue $v ): string {
		if ( FieldValue::CLEAR === $v->kind ) {
			return '';
		}
		$t = (string) $v->value;
		switch ( $field ) {
			case 'name':
				// As WordPress stores it for the user the job runs as (kses_init_filters(): wp_filter_kses on the title).
				return current_user_can( 'unfiltered_html' ) ? $t : wp_kses( $t, 'title_save_pre' );
			case 'description':
			case 'short_description':
				// wp_filter_post_kses on the content and excerpt, wp_kses_post() on a variation's description (apply()).
				return current_user_can( 'unfiltered_html' ) ? $t : wp_kses_post( $t );
			case 'regular_price':
			case 'sale_price':
			case 'weight':
			case 'length':
			case 'width':
			case 'height':
				return ProductSnapshot::dec( $t );
			case 'categories':
				// Each level as the term the import finds for it (a slug cell finds its term), else as written.
				return self::canonicalList( array_map( array( TermResolver::class, 'plain' ), TermResolver::categoryNames( self::splitPaths( $t ) ) ) );
			case 'tags':
				$tags = array();
				foreach ( RowParser::splitList( $t ) as $tag ) { // Split as applyTerms() does: ">" is no level.
					$tags[] = TermResolver::plain( TermResolver::nameOf( $tag, 'product_tag' ) );
				}
				return self::canonicalList( $tags );
			case 'shipping_class':
				return self::shippingClassSlug( $t );
			case 'sku':
				return $t;
			case 'catalog_visibility':
				return strtolower( $t );
			case 'tax_class':
				$slug = sanitize_title( $t ); // As WC_Product::set_tax_class() stores it: a class name or its slug.
				return 'standard' === $slug ? '' : $slug; // The standard class is stored as an empty slug.
		}
		return $t;
	}

	/**
	 * Slug the shipping class of a cell gets (TermResolver::shippingClassId(): an existing class by slug, then by name, else
	 * a new class whose slug WordPress makes from the name). WooCommerce's exporter writes the class name.
	 *
	 * @param string $value Slug or name.
	 * @return string
	 */
	private static function shippingClassSlug( string $value ): string {
		$value = trim( $value );
		if ( '' === $value ) {
			return '';
		}
		$term = TermResolver::shippingClass( $value );
		return strtolower( $term ? (string) $term->slug : sanitize_title( $value ) );
	}

	/**
	 * Whether a tax class slug (target()) is one WooCommerce keeps: set_tax_class() silently stores the standard class
	 * for any other value.
	 *
	 * @param string $slug Slug ('' = standard).
	 * @param string $type Product type.
	 * @return bool
	 */
	public static function validTaxClass( string $slug, string $type ): bool {
		return '' === $slug || in_array( $slug, \WC_Tax::get_tax_class_slugs(), true ) || ( 'variation' === $type && 'parent' === $slug );
	}

	/**
	 * Whether two comparable values are the same.
	 *
	 * @param string $field Field.
	 * @param string $a     Value.
	 * @param string $b     Value.
	 * @return bool
	 */
	public static function same( string $field, string $a, string $b ): bool {
		if ( 'categories' === $field || 'tags' === $field ) {
			return strtolower( $a ) === strtolower( $b );
		}
		if ( 'status' === $field ) {
			// "Published" on a scheduled product: WordPress keeps it scheduled until its date, as WooCommerce's importer does.
			return StatusAdapter::published( $a ) === StatusAdapter::published( $b );
		}
		return $a === $b;
	}

	/**
	 * Split "A > B, C" into path strings.
	 *
	 * @param string $text Cell.
	 * @return string[]
	 */
	public static function splitPaths( string $text ): array {
		$out = array();
		foreach ( RowParser::splitList( $text ) as $path ) {
			$parts = array_values(
				array_filter(
					array_map( 'trim', explode( '>', $path ) ),
					static function ( $part ) {
						return '' !== $part;
					}
				)
			);
			if ( $parts ) {
				$out[] = implode( ' > ', $parts );
			}
		}
		return $out;
	}

	/**
	 * Sorted, de-duplicated list as one comparable string.
	 *
	 * @param string[] $items Items.
	 * @return string
	 */
	public static function canonicalList( array $items ): string {
		$items = array_values( array_unique( array_map( 'strval', $items ) ) );
		sort( $items, SORT_STRING | SORT_FLAG_CASE );
		return implode( ', ', $items );
	}

	/**
	 * "A > B" paths of category ids.
	 *
	 * @param int[] $ids Term ids.
	 * @return string[]
	 */
	public static function categoryPaths( array $ids ): array {
		$out = array();
		foreach ( $ids as $id ) {
			$names = array();
			$term  = get_term( (int) $id, 'product_cat' );
			$guard = 0;
			while ( $term && ! is_wp_error( $term ) && $guard++ < 10 ) {
				array_unshift( $names, TermResolver::plain( $term->name ) ); // Stored HTML-escaped ("Home &amp; Garden").
				$term = $term->parent ? get_term( (int) $term->parent, 'product_cat' ) : null;
			}
			if ( $names ) {
				$out[] = implode( ' > ', $names );
			}
		}
		return $out;
	}

	/**
	 * Names of terms.
	 *
	 * @param int[]  $ids      Term ids.
	 * @param string $taxonomy Taxonomy.
	 * @return string[]
	 */
	public static function termNames( array $ids, string $taxonomy ): array {
		$out = array();
		foreach ( $ids as $id ) {
			$t = get_term( (int) $id, $taxonomy );
			if ( $t && ! is_wp_error( $t ) ) {
				$out[] = TermResolver::plain( $t->name );
			}
		}
		return $out;
	}

	/**
	 * Stock state after the row is applied: [manage, qty].
	 *
	 * @param \WC_Product|null $p   Existing product.
	 * @param array            $set Field => FieldValue to write.
	 * @return array {bool, int|null}
	 */
	public static function stockAfter( ?\WC_Product $p, array $set ): array {
		$manage = $p ? (bool) $p->get_manage_stock( 'edit' ) : false;
		$qty    = $p && $manage ? (int) $p->get_stock_quantity( 'edit' ) : null;
		if ( isset( $set['stock_quantity'] ) ) {
			$v = $set['stock_quantity'];
			if ( FieldValue::CLEAR === $v->kind ) {
				$manage = false;
				$qty    = null;
			} else {
				$manage = true;
				$qty    = (int) $v->value;
			}
		}
		if ( isset( $set['manage_stock'] ) && FieldValue::VALUE === $set['manage_stock']->kind ) {
			$manage = '1' === $set['manage_stock']->value;
			$qty    = $manage ? $qty : null;
		}
		return array( $manage, $qty );
	}

	/**
	 * Write one field to a product object (no save). Term based fields need ids: use applyTerms().
	 *
	 * @param \WC_Product $p     Product.
	 * @param string      $field Field.
	 * @param FieldValue  $v     Value.
	 * @param array       $set   All fields being written (stock quantity decides the managed flag).
	 * @return void
	 */
	public static function apply( \WC_Product $p, string $field, FieldValue $v, array $set = array() ): void {
		$clear = FieldValue::CLEAR === $v->kind;
		$t     = $clear ? '' : (string) $v->value;
		switch ( $field ) {
			case 'sku':
				$p->set_sku( $t );
				break;
			case 'global_unique_id':
				$p->set_global_unique_id( $t );
				break;
			case 'name':
				$p->set_name( $t );
				break;
			case 'status':
				$p->set_status( '' === $t ? 'draft' : $t );
				break;
			case 'featured':
				$p->set_featured( '1' === $t );
				break;
			case 'catalog_visibility':
				$p->set_catalog_visibility( '' === $t ? 'visible' : $t );
				break;
			case 'short_description':
				$p->set_short_description( $t );
				break;
			case 'description':
				// A variation keeps its description in meta, which WordPress' post content filter never sees: filter it the
				// same way when the user the job runs as may not post unfiltered HTML.
				$p->set_description( $p->is_type( 'variation' ) && ! current_user_can( 'unfiltered_html' ) ? wp_kses_post( $t ) : $t );
				break;
			case 'tax_status':
				$p->set_tax_status( '' === $t ? 'taxable' : strtolower( $t ) );
				break;
			case 'tax_class':
				$p->set_tax_class( 'standard' === strtolower( $t ) ? '' : $t );
				break;
			case 'stock_status':
				$p->set_stock_status( '' === $t ? 'instock' : $t );
				break;
			case 'stock_quantity':
				list( $manage, $qty ) = self::stockAfter( null, array_merge( $set, array( 'stock_quantity' => $v ) ) );
				$p->set_manage_stock( $manage );
				$p->set_stock_quantity( $qty );
				break;
			case 'manage_stock':
				$p->set_manage_stock( '1' === $t );
				break;
			case 'low_stock_amount':
				$p->set_low_stock_amount( '' === $t ? '' : (int) $t );
				break;
			case 'backorders':
				$p->set_backorders( '' === $t ? 'no' : $t );
				break;
			case 'sold_individually':
				$p->set_sold_individually( '1' === $t );
				break;
			case 'weight':
				$p->set_weight( $t );
				break;
			case 'length':
				$p->set_length( $t );
				break;
			case 'width':
				$p->set_width( $t );
				break;
			case 'height':
				$p->set_height( $t );
				break;
			case 'reviews_allowed':
				$p->set_reviews_allowed( '1' === $t );
				break;
			case 'purchase_note':
				$p->set_purchase_note( $t );
				break;
			case 'sale_price':
				$p->set_sale_price( $t );
				break;
			case 'regular_price':
				$p->set_regular_price( $t );
				break;
			case 'product_url':
				if ( $p instanceof \WC_Product_External ) {
					$p->set_product_url( $t );
				}
				break;
			case 'button_text':
				if ( $p instanceof \WC_Product_External ) {
					$p->set_button_text( $t );
				}
				break;
			case 'menu_order':
				$p->set_menu_order( (int) $t );
				break;
			case 'virtual':
				$p->set_virtual( '1' === $t );
				break;
			case 'downloadable':
				$p->set_downloadable( '1' === $t );
				break;
		}
	}

	/**
	 * Write the term based fields (creates missing terms).
	 *
	 * @param \WC_Product $p     Product.
	 * @param string      $field categories|tags|shipping_class.
	 * @param FieldValue  $v     Value.
	 * @return void
	 */
	public static function applyTerms( \WC_Product $p, string $field, FieldValue $v ): void {
		$clear = FieldValue::CLEAR === $v->kind;
		$t     = $clear ? '' : (string) $v->value;
		if ( 'categories' === $field ) {
			$p->set_category_ids( $clear ? array() : TermResolver::categoryIds( self::splitPaths( $t ) ) );
		} elseif ( 'tags' === $field ) {
			$p->set_tag_ids( $clear ? array() : TermResolver::tagIds( RowParser::splitList( $t ) ) );
		} elseif ( 'shipping_class' === $field ) {
			$p->set_shipping_class_id( $clear ? 0 : TermResolver::shippingClassId( $t ) );
		}
	}

	/**
	 * Whether a field is written through applyTerms().
	 *
	 * @param string $field Field.
	 * @return bool
	 */
	public static function isTermField( string $field ): bool {
		return in_array( $field, array( 'categories', 'tags', 'shipping_class' ), true );
	}

	/**
	 * Snapshot group of a field (price|stock|status|'').
	 *
	 * @param string $field Field.
	 * @return string
	 */
	public static function group( string $field ): string {
		return FieldRegistry::ledgerGroup( $field );
	}
}
