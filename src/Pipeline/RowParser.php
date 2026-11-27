<?php
/**
 * Cells to typed values (P09-FR-002, FR-006, FR-010).
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Pipeline;

use Rotosix\CatalogRelay\Files\CsvReader;
use Rotosix\CatalogRelay\Job\JobParams;
use Rotosix\CatalogRelay\Mapping\FieldRegistry;
use Rotosix\CatalogRelay\Mapping\FieldValue;
use Rotosix\CatalogRelay\Mapping\HeaderNormalizer;
use Rotosix\CatalogRelay\Mapping\PriceParser;
use Rotosix\CatalogRelay\Mapping\StockParser;

/**
 * Applies the frozen mapping to the cells of one record. A cell that is empty becomes UNSET ("leave the field alone"), the
 * literal [clear] becomes CLEAR, anything unparsable becomes an error that names the field.
 */
final class RowParser {

	/**
	 * Columns whose leading formula apostrophe WooCommerce's importer removes (see unescape()).
	 */
	const UNESCAPED = array( 'type', 'status', 'weight', 'length', 'width', 'height', 'stock_quantity', 'low_stock_amount', 'tax_status', 'tags' );

	/**
	 * Parse a record.
	 *
	 * @param array     $cells  Cells.
	 * @param int       $row    Row number.
	 * @param int       $offset Byte offset.
	 * @param JobParams $p      Job parameters.
	 * @return RowContext
	 */
	public static function parse( array $cells, int $row, int $offset, JobParams $p ): RowContext {
		if ( in_array( '_catalogrelay_row_no', $p->header(), true ) ) {
			$cells = CsvReader::unprotect( $cells ); // A failed-rows CSV re-imported as is: remove the formula apostrophes.
		}
		$ctx         = new RowContext();
		$ctx->row    = $row;
		$ctx->offset = $offset;
		$ctx->cells  = $cells;
		$ctx->rowKey = RowKey::of( $p->sha256(), $row, $p->rootKey() );
		$dec         = $p->decimal();
		$th          = $p->thousand();
		$published   = '';
		foreach ( $p->mapping() as $field => $index ) {
			$raw = isset( $cells[ $index ] ) ? (string) $cells[ $index ] : '';
			if ( 0 === strpos( $field, FieldRegistry::ATTR_PREFIX ) ) {
				self::attribute( $ctx, $field, $raw );
				continue;
			}
			if ( 'status' === $field ) {
				$published = strtolower( trim( self::unescape( $raw ) ) );
			}
			$value = self::field( (string) $field, $raw, $dec, $th );
			if ( FieldValue::ERROR === $value->kind ) {
				$ctx->errors[] = Issue::error( (string) $value->error, (string) $field );
				continue;
			}
			$ctx->values[ $field ] = $value;
		}
		$type = $ctx->text( 'type' );
		if ( '' !== $type ) {
			$parts = array_values( array_filter( array_map( 'trim', explode( ',', strtolower( $type ) ) ) ) );
			if ( $parts ) {
				$ctx->type = array_shift( $parts );
				// The flags after the type, as WooCommerce's importer reads them: a type cell without "virtual" makes a
				// product not virtual (also on an update).
				$ctx->values['virtual']      = FieldValue::of( in_array( 'virtual', $parts, true ) ? '1' : '0' );
				$ctx->values['downloadable'] = FieldValue::of( in_array( 'downloadable', $parts, true ) ? '1' : '0' );
			}
		}
		if ( 'variation' === $ctx->type && in_array( $published, array( '-1', 'false' ), true ) && isset( $ctx->values['status'] ) ) {
			// WooCommerce's exporter writes -1 for every variation of a draft parent, whatever the variation's own status;
			// its importer reads -1 on a variation as published (enabled), and so does this one.
			$ctx->values['status'] = FieldValue::of( 'publish' );
		}
		$ctx->parent = $ctx->text( 'parent' );
		if ( 1 === preg_match( '/^\d+$/', $ctx->parent ) && isset( $p->mapping()['parent'] ) && self::idColumn( (string) ( $p->header()[ $p->mapping()['parent'] ] ?? '' ) ) ) {
			// "Post parent" / "Parent ID" (WebToffee and similar exports) hold the parent's post ID, 0 for none; WooCommerce's
			// own "Parent" column holds a SKU or id:N.
			$ctx->parent = 0 === (int) $ctx->parent ? '' : 'id:' . (int) $ctx->parent;
		}
		return $ctx;
	}

	/**
	 * Whether a parent column holds post IDs rather than SKUs (by its header).
	 *
	 * @param string $header Header text.
	 * @return bool
	 */
	private static function idColumn( string $header ): bool {
		return in_array( HeaderNormalizer::key( $header ), array( 'post parent', 'parent id' ), true );
	}

	/**
	 * Parse one mapped field.
	 *
	 * @param string $field Field key.
	 * @param string $raw   Cell.
	 * @param string $dec   Decimal separator.
	 * @param string $th    Thousand separator.
	 * @return FieldValue
	 */
	public static function field( string $field, string $raw, string $dec, string $th ): FieldValue {
		if ( in_array( $field, self::UNESCAPED, true ) ) {
			$raw = self::unescape( $raw );
		}
		switch ( FieldRegistry::kind( $field ) ) {
			case 'price':
				return PriceParser::parse( $raw, $dec, $th );
			case 'stock':
				return StockParser::parse( $raw, $dec, $th );
			case 'decimal':
				$v = PriceParser::parse( $raw, $dec, $th );
				return FieldValue::ERROR === $v->kind ? FieldValue::error( 'invalid_number' ) : $v;
			case 'int':
				$v = FieldValue::text( $raw );
				if ( FieldValue::VALUE === $v->kind && 1 !== preg_match( 'menu_order' === $field ? '/^-?\d+$/' : '/^\d+$/', (string) $v->value ) ) {
					return FieldValue::error( 'id' === $field ? 'invalid_id' : 'invalid_number' );
				}
				if ( 'id' === $field && FieldValue::VALUE === $v->kind && (int) $v->value < 1 ) {
					return FieldValue::error( 'invalid_id' );
				}
				return $v;
			case 'bool':
				return self::boolean( $raw );
			case 'status':
				$v = FieldValue::text( $raw );
				if ( FieldValue::VALUE === $v->kind ) {
					$map = array(
						'1'       => 'publish',
						'publish' => 'publish',
						'0'       => 'private',
						'private' => 'private',
						'-1'      => 'draft',
						'draft'   => 'draft',
						'2'       => 'pending',
						'pending' => 'pending',
						'true'    => 'publish',
						'false'   => 'draft',
					);
					$l   = strtolower( (string) $v->value );
					return isset( $map[ $l ] ) ? FieldValue::of( $map[ $l ] ) : FieldValue::error( 'invalid_value' );
				}
				return $v;
			case 'stock_status':
				$v = FieldValue::text( $raw );
				if ( FieldValue::VALUE === $v->kind ) {
					$map = array(
						'1'            => 'instock',
						'instock'      => 'instock',
						'in stock'     => 'instock',
						'0'            => 'outofstock',
						'outofstock'   => 'outofstock',
						'out of stock' => 'outofstock',
						'-1'           => 'onbackorder',
						'backorder'    => 'onbackorder',
						'onbackorder'  => 'onbackorder',
						'on backorder' => 'onbackorder',
					);
					$l   = strtolower( (string) $v->value );
					return isset( $map[ $l ] ) ? FieldValue::of( $map[ $l ] ) : FieldValue::error( 'invalid_value' );
				}
				return $v;
			case 'type':
				return FieldValue::text( $raw );
			default:
				switch ( $field ) {
					case 'backorders':
						return self::backorders( $raw );
					case 'catalog_visibility':
						return self::choice( $raw, array( 'visible', 'catalog', 'search', 'hidden' ) );
					case 'tax_status':
						return self::choice( $raw, array( 'taxable', 'shipping', 'none' ) );
					case 'description':
					case 'short_description':
						return self::description( $raw );
					case 'sku':
					case 'parent':
					case 'button_text':
						return self::clean( FieldValue::text( $raw ), 'wc_clean' );
					case 'global_unique_id':
						return self::gtin( $raw );
					case 'purchase_note':
						return self::clean( FieldValue::text( $raw ), 'wp_kses_post' );
					case 'product_url':
						return self::clean( FieldValue::text( $raw ), 'esc_url_raw' );
				}
				return FieldValue::text( $raw );
		}
	}

	/**
	 * Values a yes/no or fixed-choice column accepts (for the invalid_value message); empty for other columns.
	 *
	 * @param string $field Field key.
	 * @return string[]
	 */
	public static function accepted( string $field ): array {
		if ( 'bool' === FieldRegistry::kind( $field ) || 1 === preg_match( '/^attr:\d+:(visible|global)$/', $field ) ) {
			return array( '1', '0', 'yes', 'no', 'true', 'false' );
		}
		$lists = array(
			'status'             => array( '1', '0', '-1', '2', 'publish', 'private', 'draft', 'pending' ),
			'stock_status'       => array( '1', '0', '-1', 'backorder', 'instock', 'outofstock', 'onbackorder' ),
			'backorders'         => array( '0', '1', '-1', 'notify', 'no', 'yes' ),
			'catalog_visibility' => array( 'visible', 'catalog', 'search', 'hidden' ),
			'tax_status'         => array( 'taxable', 'shipping', 'none' ),
		);
		if ( 'tax_class' === $field && class_exists( 'WC_Tax' ) ) {
			return array_merge( array( 'standard' ), \WC_Tax::get_tax_class_slugs() );
		}
		return $lists[ $field ] ?? array();
	}

	/**
	 * One of a fixed set of lower-case values (WooCommerce rejects anything else only when the product is saved, so the
	 * preflight has to refuse it here to reach the same verdict as the import).
	 *
	 * @param string   $raw     Cell.
	 * @param string[] $allowed Allowed values.
	 * @return FieldValue
	 */
	private static function choice( string $raw, array $allowed ): FieldValue {
		$v = FieldValue::text( $raw );
		if ( FieldValue::VALUE !== $v->kind ) {
			return $v;
		}
		$l = strtolower( (string) $v->value );
		return in_array( $l, $allowed, true ) ? FieldValue::of( $l ) : FieldValue::error( 'invalid_value' );
	}

	/**
	 * Yes/no cell: 1/yes/true/y or 0/no/false/n/-1.
	 *
	 * @param string $raw Cell.
	 * @return FieldValue
	 */
	private static function boolean( string $raw ): FieldValue {
		$v = FieldValue::text( $raw );
		if ( FieldValue::VALUE !== $v->kind ) {
			return $v;
		}
		$l = strtolower( (string) $v->value );
		if ( in_array( $l, array( '1', 'yes', 'true', 'y' ), true ) ) {
			return FieldValue::of( '1' );
		}
		if ( in_array( $l, array( '0', 'no', 'false', 'n', '-1' ), true ) ) {
			return FieldValue::of( '0' );
		}
		return FieldValue::error( 'invalid_value' );
	}

	/**
	 * Description: a WooCommerce export writes a line break as the two characters \n (and a literal \n as \\n), turn them
	 * back (the reverse of WC_Product_CSV_Exporter::filter_description_field(), as WooCommerce's own importer does).
	 *
	 * @param string $raw Cell.
	 * @return FieldValue
	 */
	private static function description( string $raw ): FieldValue {
		$v = FieldValue::text( $raw );
		if ( FieldValue::VALUE !== $v->kind ) {
			return $v;
		}
		$parts = explode( '\\\\n', (string) $v->value );
		foreach ( $parts as $i => $part ) {
			$parts[ $i ] = str_replace( '\\n', "\n", $part );
		}
		return FieldValue::of( implode( '\\n', $parts ) );
	}

	/**
	 * Sanitize a value the way WooCommerce's product editor, REST API and importer do before it is stored (these fields
	 * are post meta, which WordPress' content filters never see). A value that sanitizes to nothing is not written.
	 *
	 * @param FieldValue $v  Value.
	 * @param callable   $fn wc_clean, wp_kses_post or esc_url_raw.
	 * @return FieldValue
	 */
	private static function clean( FieldValue $v, callable $fn ): FieldValue {
		if ( FieldValue::VALUE !== $v->kind ) {
			return $v;
		}
		$t = trim( (string) call_user_func( $fn, (string) $v->value ) );
		return '' === $t ? FieldValue::unset() : FieldValue::of( $t );
	}

	/**
	 * GTIN, UPC, EAN or ISBN in the form WooCommerce stores it (WC_Product::set_global_unique_id() keeps digits, hyphens and
	 * a final X): the match, the scan and the preview compare the stored form. A value WooCommerce would refuse, or reduce
	 * to nothing (and so clear the stored one), is an error.
	 *
	 * @param string $raw Cell.
	 * @return FieldValue
	 */
	private static function gtin( string $raw ): FieldValue {
		$v = FieldValue::text( $raw );
		if ( FieldValue::VALUE !== $v->kind ) {
			return $v;
		}
		$t = (string) preg_replace( '/[^0-9Xx\-]/', '', (string) $v->value );
		return '' === $t || 1 !== preg_match( '/^[0-9\-]*[0-9Xx]?$/', $t ) ? FieldValue::error( 'invalid_value' ) : FieldValue::of( $t );
	}

	/**
	 * Remove the apostrophe WooCommerce's exporter puts before a value that starts with = + - or @ (WC's unescape_data(),
	 * applied to the same columns as its importer does).
	 *
	 * @param string $raw Cell.
	 * @return string
	 */
	private static function unescape( string $raw ): string {
		$t = trim( $raw );
		return strlen( $t ) > 1 && "'" === $t[0] && false !== strpos( '=+-@', $t[1] ) ? substr( $t, 1 ) : $raw;
	}

	/**
	 * Backorders: 0/1/notify (core export) or no/yes/notify.
	 *
	 * @param string $raw Cell.
	 * @return FieldValue
	 */
	private static function backorders( string $raw ): FieldValue {
		$v = FieldValue::text( $raw );
		if ( FieldValue::VALUE !== $v->kind ) {
			return $v;
		}
		$map = array(
			'0'      => 'no',
			'no'     => 'no',
			'1'      => 'yes',
			'yes'    => 'yes',
			'notify' => 'notify',
			'-1'     => 'notify',
		);
		$l   = strtolower( (string) $v->value );
		return isset( $map[ $l ] ) ? FieldValue::of( $map[ $l ] ) : FieldValue::error( 'invalid_value' );
	}

	/**
	 * One attribute column.
	 *
	 * @param RowContext $ctx   Context.
	 * @param string     $field Field key attr:N:part.
	 * @param string     $raw   Cell.
	 * @return void
	 */
	private static function attribute( RowContext $ctx, string $field, string $raw ): void {
		if ( 1 !== preg_match( '/^attr:(\d+):(\w+)$/', $field, $m ) ) {
			return;
		}
		$n    = (int) $m[1];
		$part = $m[2];
		$raw  = trim( $raw );
		if ( ! isset( $ctx->attrs[ $n ] ) ) {
			$ctx->attrs[ $n ] = array(
				'name'    => '',
				'values'  => array(),
				'visible' => null,
				'global'  => null,
				'default' => '',
			);
		}
		// Names, values and the default are cleaned with wc_clean() as WooCommerce's importer, product editor and REST API
		// clean them, before they are compared or written.
		switch ( $part ) {
			case 'name':
				$ctx->attrs[ $n ]['name'] = trim( (string) wc_clean( $raw ) );
				break;
			case 'values':
				$values = array();
				foreach ( self::splitList( self::unescape( $raw ) ) as $value ) {
					$value = trim( (string) wc_clean( $value ) );
					if ( '' !== $value ) {
						$values[] = $value;
					}
				}
				$ctx->attrs[ $n ]['values'] = $values;
				break;
			case 'visible':
			case 'global':
				$v = self::boolean( $raw );
				if ( FieldValue::ERROR === $v->kind ) {
					$ctx->errors[] = Issue::error( (string) $v->error, $field );
				}
				$ctx->attrs[ $n ][ $part ] = FieldValue::VALUE === $v->kind ? '1' === $v->value : null;
				break;
			case 'default':
				$ctx->attrs[ $n ]['default'] = trim( (string) wc_clean( $raw ) );
				break;
		}
	}

	/**
	 * Split a comma list; "\," is a literal comma.
	 *
	 * @param string $raw Text.
	 * @return string[]
	 */
	public static function splitList( string $raw ): array {
		if ( '' === trim( $raw ) ) {
			return array();
		}
		$parts = preg_split( '/(?<!\\\\),/', $raw );
		$out   = array();
		foreach ( (array) $parts as $part ) {
			$part = trim( str_replace( '\\,', ',', $part ) );
			if ( '' !== $part ) {
				$out[] = $part;
			}
		}
		return $out;
	}
}
