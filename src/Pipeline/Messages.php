<?php
/**
 * Translated texts of the row codes.
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Pipeline;

/**
 * Codes are stored; texts are produced when they are shown, so they follow the viewer's language.
 */
final class Messages {

	/**
	 * Text for a code.
	 *
	 * @param string $code   Code.
	 * @param string $detail Detail (field names).
	 * @return string
	 */
	public static function text( string $code, string $detail = '' ): string {
		switch ( $code ) {
			case 'invalid_price':
				$t = __( 'The price is not a valid number (letters, currency symbols and negative values are not allowed).', 'catalogrelay' );
				break;
			case 'ambiguous_decimal':
				$t = __( 'The price uses a different decimal separator than the store. Choose the decimal separator of the file in the import options.', 'catalogrelay' );
				break;
			case 'invalid_stock':
				$t = __( 'The stock quantity is not a whole number.', 'catalogrelay' );
				break;
			case 'invalid_number':
				$t = __( 'A numeric column contains a value that is not a number.', 'catalogrelay' );
				break;
			case 'invalid_value':
				$t       = __( 'The value is not one this column accepts.', 'catalogrelay' );
				$allowed = RowParser::accepted( $detail );
				if ( $allowed ) {
					/* translators: %s: comma separated list of accepted values */
					$t .= ' ' . sprintf( __( 'Accepted values: %s.', 'catalogrelay' ), implode( ', ', $allowed ) );
				}
				break;
			case 'invalid_id':
				$t = __( 'The ID is not a positive whole number.', 'catalogrelay' );
				break;
			case 'missing_name':
				$t = __( 'A new product needs a name.', 'catalogrelay' );
				break;
			case 'unsupported_type':
				$t = __( 'This product type cannot be imported (supported: simple, external, variable, variation).', 'catalogrelay' );
				break;
			case 'type_conflict':
				$t = __( 'The product type in the file differs from the existing product. Converting product types is not supported.', 'catalogrelay' );
				break;
			case 'id_not_found':
				$t = __( 'No product with this ID exists and no SKU or GTIN matched.', 'catalogrelay' );
				break;
			case 'sku_conflict':
				$t = __( 'The ID and the SKU belong to different products. Nothing was changed.', 'catalogrelay' );
				break;
			case 'gtin_conflict':
				$t = __( 'The GTIN belongs to a different product than the ID or SKU.', 'catalogrelay' );
				break;
			case 'sku_exists_other':
				$t = __( 'The SKU already belongs to a different kind of product or to a variation of another parent.', 'catalogrelay' );
				break;
			case 'duplicate_sku_in_file':
				$t = __( 'The SKU appears earlier in the same file.', 'catalogrelay' );
				break;
			case 'duplicate_gtin_in_file':
				$t = __( 'The GTIN, UPC, EAN or ISBN appears earlier in the same file.', 'catalogrelay' );
				break;
			case 'orphan_variation':
				$t = __( 'The parent product of this variation does not exist (no placeholder product is created).', 'catalogrelay' );
				break;
			case 'child_before_parent':
				$t = __( 'The variation comes before its parent row. Move the parent row above its variations.', 'catalogrelay' );
				break;
			case 'attribute_mismatch':
				$t = __( 'The variation uses attributes that the parent product does not have.', 'catalogrelay' );
				break;
			case 'attribute_invalid':
				$t = __( 'WooCommerce cannot create a global attribute with this name (a reserved word or too long). Create the attribute under Products > Attributes or use another name.', 'catalogrelay' );
				break;
			case 'write_failed':
				$t = __( 'WooCommerce refused to save the product.', 'catalogrelay' );
				break;
			case 'reconcile_uncertain':
				$t = __( 'The import was interrupted and it could not be determined whether this row was written. Retry the row.', 'catalogrelay' );
				break;
			case 'crashed_repeatedly':
				$t = __( 'The import was interrupted repeatedly while writing this row and gave up on it.', 'catalogrelay' );
				break;
			case 'exception':
				$t = __( 'An unexpected error occurred while importing this row.', 'catalogrelay' );
				break;
			case 'memory':
				$t = __( 'The row was not imported because the server stayed low on memory.', 'catalogrelay' );
				break;
			case 'no_match':
				$t = __( 'No existing product matched (update-only mode).', 'catalogrelay' );
				break;
			case 'exists':
				$t = __( 'The product already exists (create-only mode).', 'catalogrelay' );
				break;
			case 'not_supported_yet':
				$t = __( 'This row type is not supported yet.', 'catalogrelay' );
				break;
			case 'image_failed':
				$t = __( 'An image could not be downloaded; the product was imported without it.', 'catalogrelay' );
				break;
			case 'image_blocked':
				$t = __( 'An image URL was blocked (private or reserved address, or an unsafe URL).', 'catalogrelay' );
				break;
			case 'attribute_value_added':
				$t = __( 'A new attribute value was added to the parent product.', 'catalogrelay' );
				break;
			case 'images_not_cleared':
				$t = __( 'Removing images with [clear] is not supported; the images were left unchanged.', 'catalogrelay' );
				break;
			case 'no_key_create':
				$t = __( 'The row has neither ID nor SKU: it will be created, and a row key prevents duplicates when the import is resumed.', 'catalogrelay' );
				break;
			case 'sale_gt_regular':
				$t = __( 'The sale price is higher than the regular price.', 'catalogrelay' );
				break;
			case 'empty_price':
				$t = __( 'A new product has no price.', 'catalogrelay' );
				break;
			case 'changed_during_resume':
				$t = __( 'The product changed while the import was interrupted; the newer value was kept.', 'catalogrelay' );
				break;
			case 'price_changed':
				$t = __( 'The price changed after the import.', 'catalogrelay' );
				break;
			case 'status_changed':
				$t = __( 'The status changed after the import.', 'catalogrelay' );
				break;
			case 'modified_after_import':
				$t = __( 'The product was edited after the import.', 'catalogrelay' );
				break;
			case 'has_orders':
				$t = __( 'An order refers to this product, so it is not moved to the trash.', 'catalogrelay' );
				break;
			case 'clamped_zero':
				$t = __( 'The restored stock would be negative and was set to zero.', 'catalogrelay' );
				break;
			case 'gone':
				$t = __( 'The product was deleted or trashed after the import and is skipped.', 'catalogrelay' );
				break;
			default:
				$t = $code;
		}
		return '' === $detail ? $t : $t . ' (' . $detail . ')';
	}
}
