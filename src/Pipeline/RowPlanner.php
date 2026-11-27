<?php
/**
 * Decides what a row does: match, validate, compare (P09-FR-006, FR-007, FR-010, FR-011).
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Pipeline;

use Rotosix\CatalogRelay\Images\ImageAction;
use Rotosix\CatalogRelay\Job\JobParams;
use Rotosix\CatalogRelay\Job\JobRowsRepo;
use Rotosix\CatalogRelay\Mapping\FieldValue;

/**
 * Read-only: loads existing products and compares, never writes. The real import executes the returned plan with
 * ProductWriter, the dry run reports it. All validators of the preflight live here, so the preflight and the import
 * reach the same verdict for the same row.
 */
final class RowPlanner {

	const TYPES = array( 'simple', 'variable', 'variation', 'external' );

	/**
	 * Matcher.
	 *
	 * @var Matcher
	 */
	private $matcher;

	/**
	 * Constructor.
	 *
	 * @param Matcher|null $matcher Matcher.
	 */
	public function __construct( ?Matcher $matcher = null ) {
		$this->matcher = $matcher ? $matcher : new Matcher();
	}

	/**
	 * Plan a row.
	 *
	 * @param RowContext $c     Row.
	 * @param JobParams  $p     Job parameters.
	 * @param ScanState  $scan  File scan.
	 * @param bool       $dry   Dry run: a parent that is created earlier in the file counts as existing.
	 * @param int        $jobId Dry run job: its recorded rows tell what the earlier rows of the file will do in the import.
	 * @return RowPlan
	 */
	public function plan( RowContext $c, JobParams $p, ScanState $scan, bool $dry = false, int $jobId = 0 ): RowPlan {
		if ( $c->errors ) {
			return RowPlan::fail( $c->errors[0]->code, $c->errors[0]->detail );
		}
		if ( '' !== $c->type && ! in_array( $c->type, self::TYPES, true ) ) {
			return RowPlan::fail( 'unsupported_type', 'type' );
		}
		if ( $scan->available && '' !== $c->sku() ) {
			$first = $scan->firstRow( ScanState::hash( $c->sku() ) );
			if ( $first > 0 && $first !== $c->row ) {
				return RowPlan::fail( 'duplicate_sku_in_file', 'sku' );
			}
		}
		if ( $scan->available && '' !== $c->text( 'global_unique_id' ) ) {
			// A GTIN names one product: a later row with it would overwrite (or be refused) whatever the first row wrote.
			$first = $scan->firstGtinRow( ScanState::hash( $c->text( 'global_unique_id' ) ) );
			if ( $first > 0 && $first !== $c->row ) {
				return RowPlan::fail( 'duplicate_gtin_in_file', 'global_unique_id' );
			}
		}
		$m = $this->matcher->match( $c );
		if ( '' !== $m->error ) {
			return RowPlan::fail( $m->error, 'id,sku' );
		}
		$mode     = (string) $p->option( 'mode', 'create_update' );
		$existing = $m->id > 0 ? Fresh::product( $m->id ) : null;
		if ( $m->id > 0 && ! $existing ) {
			return RowPlan::fail( 'id_not_found', 'id' );
		}
		if ( ! $existing && 'update_only' === $mode ) {
			return RowPlan::skip( 'no_match' );
		}
		if ( $existing && 'create_only' === $mode ) {
			return RowPlan::skip( 'exists' );
		}
		$type = $c->type;
		if ( $existing ) {
			$etype = $existing->get_type();
			if ( '' === $type ) {
				$type = $etype;
			} elseif ( $type !== $etype ) {
				return RowPlan::fail( 'sku' === $m->via ? 'sku_exists_other' : 'type_conflict', 'gtin' === $m->via ? 'type,global_unique_id' : 'type' );
			}
		}
		if ( '' === $type ) {
			$type = '' !== $c->parent ? 'variation' : 'simple';
		}
		if ( ! in_array( $type, self::TYPES, true ) ) {
			return RowPlan::fail( 'unsupported_type', 'type' );
		}
		$tax = $c->value( 'tax_class' );
		if ( FieldValue::VALUE === $tax->kind && ! ProductFields::validTaxClass( ProductFields::target( 'tax_class', $tax ), $type ) ) {
			return RowPlan::fail( 'invalid_value', 'tax_class' ); // WooCommerce would store the standard class instead.
		}
		$only = $existing ? self::onlyFields( $p ) : array();
		$plan = 'variation' === $type ? $this->planVariation( $c, $p, $scan, $existing, $only, $dry, $jobId ) : $this->planProduct( $c, $existing, $type, $only );
		if ( RowPlan::FAIL === $plan->kind ) {
			return $plan;
		}
		$this->finish( $plan, $c, $existing, $type, $only );
		$plan->via  = $m->via;
		$plan->type = $type;
		return $plan;
	}

	/**
	 * Fields an update is limited to (empty = all).
	 *
	 * @param JobParams $p Params.
	 * @return string[]
	 */
	private static function onlyFields( JobParams $p ): array {
		return array_values( array_filter( (array) $p->option( 'only_fields', array() ) ) );
	}

	/**
	 * Whether the attributes may be written.
	 *
	 * @param string[] $only Allowed fields (empty = all).
	 * @return bool
	 */
	private static function attributesAllowed( array $only ): bool {
		return ! $only || in_array( 'attributes', $only, true );
	}

	/**
	 * Plan a simple, external or variable product row.
	 *
	 * @param RowContext       $c        Row.
	 * @param \WC_Product|null $existing Existing product.
	 * @param string           $type     Type.
	 * @param string[]         $only     Allowed fields (empty = all).
	 * @return RowPlan
	 */
	private function planProduct( RowContext $c, ?\WC_Product $existing, string $type, array $only ): RowPlan {
		$plan                              = new RowPlan();
		list( $plan->set, $plan->changes ) = $this->compare( $existing, $c, $only, $type );
		if ( $existing ) {
			$plan->product = $existing;
			if ( self::attributesAllowed( $only ) && AttributeBuilder::given( $c ) && AttributeBuilder::desiredSignature( $c ) !== AttributeBuilder::currentSignature( $existing ) ) {
				$plan->attrsChanged = true;
				$plan->changes[]    = array(
					'f'   => 'attributes',
					'old' => AttributeBuilder::currentSignature( $existing ),
					'new' => AttributeBuilder::desiredSignature( $c ),
				);
			}
			$defaults = 'variable' === $type && self::attributesAllowed( $only ) ? AttributeBuilder::defaults( $c ) : null;
			$current  = AttributeBuilder::defaultsSignature( (array) $existing->get_default_attributes( 'edit' ) );
			if ( null !== $defaults && AttributeBuilder::defaultsSignature( $defaults ) !== $current ) {
				$plan->attrsChanged = true;
				$plan->changes[]    = array(
					'f'   => 'default_attributes',
					'old' => $current,
					'new' => AttributeBuilder::defaultsSignature( $defaults ),
				);
			}
		} else {
			if ( '' === $c->text( 'name' ) ) {
				return RowPlan::fail( 'missing_name', 'name' );
			}
			$plan->attrsChanged = (bool) AttributeBuilder::given( $c );
		}
		$bad = $plan->attrsChanged ? AttributeBuilder::invalidGlobal( $c ) : '';
		if ( '' !== $bad ) {
			return RowPlan::fail( 'attribute_invalid', $bad ); // WooCommerce cannot create this global attribute.
		}
		return $plan;
	}

	/**
	 * Plan a variation row.
	 *
	 * @param RowContext       $c        Row.
	 * @param JobParams        $p        Params.
	 * @param ScanState        $scan     Scan.
	 * @param \WC_Product|null $existing Existing variation.
	 * @param string[]         $only     Allowed fields (empty = all).
	 * @param bool             $dry      Dry run.
	 * @param int              $jobId    Dry run job.
	 * @return RowPlan
	 */
	private function planVariation( RowContext $c, JobParams $p, ScanState $scan, ?\WC_Product $existing, array $only, bool $dry, int $jobId ): RowPlan {
		$ref       = $c->parent;
		$parent_id = 0;
		$virtual   = false;
		$file      = null;
		if ( '' === $ref && $existing ) {
			$parent_id = (int) $existing->get_parent_id();
		} elseif ( '' === $ref ) {
			return RowPlan::fail( 'orphan_variation', 'parent' );
		} elseif ( 1 === preg_match( '/^id:(\d+)$/i', $ref, $m ) ) {
			$parent_id = (int) $m[1];
		} else {
			$parent_id = (int) wc_get_product_id_by_sku( $ref );
		}
		$parent = $parent_id > 0 ? Fresh::product( $parent_id ) : null;
		if ( $parent && ! $parent->is_type( 'variable' ) ) {
			return RowPlan::fail( 'orphan_variation', 'parent' );
		}
		if ( ! $parent ) {
			if ( ! $scan->available ) {
				return RowPlan::fail( 'orphan_variation', 'parent' );
			}
			$hash  = ScanState::hash( $ref );
			$first = 1 === preg_match( '/^id:/i', $ref ) ? 0 : $scan->firstRow( $hash );
			if ( $first > $c->row ) {
				return RowPlan::fail( 'child_before_parent', 'parent' );
			}
			$rec = $first > 0 ? $scan->record( $first ) : null;
			// The import only finds a parent its row really created: one whose own row fails or is skipped leaves none.
			if ( ! $rec || ScanState::T_VARIABLE !== $rec['type'] || $rec['bad'] || ! $dry || ( $jobId > 0 && JobRowsRepo::notWritten( $jobId, $first ) ) ) {
				return RowPlan::fail( 'orphan_variation', 'parent' );
			}
			if ( $existing ) {
				return RowPlan::fail( 'sku_exists_other', 'parent' ); // An existing variation belongs to a parent that exists already.
			}
			$virtual = true;
			$file    = $scan->parentAttributeSet( $hash );
		} elseif ( $dry ) {
			$file = $this->attributesSetEarlier( $c, $parent, $scan, self::onlyFields( $p ), $jobId );
		}
		if ( $existing && $parent && (int) $existing->get_parent_id() !== (int) $parent->get_id() ) {
			return RowPlan::fail( 'sku_exists_other', 'parent' );
		}
		$attrs = array(
			'error'  => '',
			'detail' => '',
			'values' => array(),
			'add'    => array(),
			'flag'   => array(),
		);
		if ( ! $existing || self::attributesAllowed( $only ) ) {
			// "Only update fields" without the attributes: an existing variation's attributes are neither checked nor written.
			$attrs = AttributeBuilder::forVariation( $c, $parent, $file );
		}
		if ( '' !== $attrs['error'] ) {
			return RowPlan::fail( $attrs['error'], $attrs['detail'] );
		}
		$plan                              = new RowPlan();
		list( $plan->set, $plan->changes ) = $this->compare( $existing, $c, $only, 'variation' );
		$plan->parentId                    = $parent ? (int) $parent->get_id() : 0;
		$plan->virtualParent               = $virtual;
		$plan->product                     = $existing;
		$plan->varAttrs                    = $attrs['values'];
		$plan->parentAdd                   = $attrs['add'];
		$plan->parentFlag                  = $attrs['flag'];
		if ( $attrs['add'] ) {
			// One warning: the rows of a job are unique per code, a second one would replace the first.
			$plan->warnings[] = Issue::warning( 'attribute_value_added', implode( ', ', array_map( 'strval', array_keys( $attrs['add'] ) ) ) );
		}
		if ( $existing ) {
			$current = (array) $existing->get_attributes( 'edit' );
			foreach ( $attrs['values'] as $k => $v ) {
				if ( ! isset( $current[ $k ] ) || (string) $current[ $k ] !== (string) $v ) {
					$plan->attrsChanged = true;
					$plan->changes[]    = array(
						'f'   => 'attribute:' . $k,
						'old' => isset( $current[ $k ] ) ? (string) $current[ $k ] : '',
						'new' => (string) $v,
					);
				}
			}
			foreach ( $attrs['add'] as $name => $values ) {
				// The parent gains a value even when the variation itself is unchanged: that is a write too.
				$plan->changes[] = array(
					'f'   => 'parent_attribute:' . AttributeBuilder::cmp( (string) $name ),
					'old' => '',
					'new' => implode( ', ', array_map( 'strval', $values ) ),
				);
			}
			foreach ( $attrs['flag'] as $name ) {
				// The parent attribute becomes a variation attribute: a write of the parent too.
				$plan->changes[] = array(
					'f'   => 'parent_variation:' . AttributeBuilder::cmp( (string) $name ),
					'old' => '0',
					'new' => '1',
				);
			}
		} else {
			$plan->attrsChanged = (bool) $attrs['values'];
		}
		return $plan;
	}

	/**
	 * Dry run: the attributes an earlier row of the file gives an existing parent. The import runs that row first and
	 * replaces the parent's attributes with the row's (AttributeBuilder::build()), so the variation is checked against them.
	 *
	 * @param RowContext  $c      Variation row.
	 * @param \WC_Product $parent Existing parent.
	 * @param ScanState   $scan   Scan.
	 * @param string[]    $only   Allowed fields of the job (empty = all).
	 * @param int         $jobId  Dry run job.
	 * @return array|null Scan attribute set, or null when the parent keeps its own attributes.
	 */
	private function attributesSetEarlier( RowContext $c, \WC_Product $parent, ScanState $scan, array $only, int $jobId ): ?array {
		$sku = (string) $parent->get_sku( 'edit' );
		if ( ! $scan->available || $jobId < 1 || '' === $sku || ! self::attributesAllowed( $only ) ) {
			return null;
		}
		$hash  = ScanState::hash( $sku );
		$first = $scan->firstRow( $hash );
		$rec   = $first > 0 && $first < $c->row ? $scan->record( $first ) : null;
		$set   = $scan->parentAttributeSet( $hash );
		// A row without type is planned as the existing product's type; an explicit other type fails (and is recorded).
		if ( ! $rec || ! in_array( $rec['type'], array( ScanState::T_VARIABLE, ScanState::T_SIMPLE ), true ) || $rec['bad'] || ! $set || ! $set['names'] ) {
			return null;
		}
		if ( AttributeBuilder::signatureOf( self::scanAttributes( $set ) ) === AttributeBuilder::currentSignature( $parent ) || JobRowsRepo::notWritten( $jobId, $first ) ) {
			return null; // The parent row leaves the attributes as they are.
		}
		return $set;
	}

	/**
	 * Attribute list ({name, values}) of a scan attribute set.
	 *
	 * @param array $set Scan attribute set.
	 * @return array[]
	 */
	private static function scanAttributes( array $set ): array {
		$out = array();
		foreach ( (array) $set['names'] as $name ) {
			$cmp   = AttributeBuilder::cmp( (string) $name );
			$out[] = array(
				'name'   => (string) $name,
				'values' => (array) ( $set['values'][ $cmp ] ?? array() ),
				'global' => ! empty( $set['global'][ $cmp ] ),
			);
		}
		return $out;
	}

	/**
	 * Images, warnings and the kind of a plan (the same for every product type).
	 *
	 * @param RowPlan          $plan     Plan.
	 * @param RowContext       $c        Row.
	 * @param \WC_Product|null $existing Existing product.
	 * @param string           $type     Type.
	 * @param string[]         $only     Allowed fields (empty = all).
	 * @return void
	 */
	private function finish( RowPlan $plan, RowContext $c, ?\WC_Product $existing, string $type, array $only ): void {
		if ( ! $only || in_array( 'images', $only, true ) ) {
			$images = $c->value( 'images' );
			if ( FieldValue::VALUE === $images->kind ) {
				$plan->images = RowParser::splitList( (string) $images->value );
			} elseif ( FieldValue::CLEAR === $images->kind ) {
				$plan->warnings[] = Issue::warning( 'images_not_cleared', 'images' ); // Images are never removed (they are not in the snapshot).
			}
			if ( $existing && $plan->images && ImageAction::inPlace( $existing, $plan->images ) ) {
				$plan->images = array(); // The product already shows these images in this order: nothing to download or save.
			}
		}
		$this->warnings( $plan, $c, $existing, $type );
		if ( $existing ) {
			$plan->kind = ( $plan->changes || $plan->images ) ? RowPlan::UPDATE : RowPlan::UNCHANGED;
		} else {
			$plan->kind = RowPlan::CREATE;
		}
	}

	/**
	 * Compare the row with the existing product (or collect everything for a new one).
	 *
	 * @param \WC_Product|null $existing Existing product.
	 * @param RowContext       $c        Row.
	 * @param string[]         $only     Allowed fields (empty = all).
	 * @param string           $type     Product type.
	 * @return array {set: field => FieldValue, changes: array[]}
	 */
	private function compare( ?\WC_Product $existing, RowContext $c, array $only, string $type ): array {
		$set     = array();
		$changes = array();
		$show    = array( 'sku', 'name', 'regular_price', 'sale_price', 'stock_quantity', 'status' );
		$manage  = $existing ? self::manageAfter( $existing, $c, $only ) : null;
		foreach ( ProductFields::diffable() as $f ) {
			if ( $only && ! in_array( $f, $only, true ) ) {
				continue;
			}
			$v = $c->value( $f );
			if ( ! $v->isSet() ) {
				continue;
			}
			if ( 'variable' === $type && in_array( $f, array( 'regular_price', 'sale_price' ), true ) ) {
				continue; // The parent's price range comes from its variations.
			}
			if ( ! self::kept( $f, $type, $manage ) ) {
				continue;
			}
			$new = ProductFields::target( $f, $v );
			if ( $existing ) {
				$cur = ProductFields::current( $existing, $f );
				if ( null === $cur ) {
					continue;
				}
				if ( ProductFields::same( $f, $cur, $new ) ) {
					continue;
				}
				$set[ $f ] = $v;
				$changes[] = array(
					'f'   => $f,
					'old' => $cur,
					'new' => $new,
				);
			} else {
				$set[ $f ] = $v;
				if ( in_array( $f, $show, true ) ) {
					$changes[] = array(
						'f'   => $f,
						'old' => '',
						'new' => $new,
					);
				}
			}
		}
		return array( $set, $changes );
	}

	/**
	 * Whether WooCommerce keeps a field's value on this product: it refuses stock values on an external product (its setters
	 * throw), generates a variation's name and stores no short description, categories or tags for a variation, resets
	 * backorders and the low stock amount when stock is not managed, and derives the stock status of a managed or variable
	 * product. A value it would not keep is neither compared nor written, so the row can be unchanged.
	 *
	 * @param string    $f      Field.
	 * @param string    $type   Product type.
	 * @param bool|null $manage Whether stock is managed after the row (existing product), null for a new one.
	 * @return bool
	 */
	private static function kept( string $f, string $type, ?bool $manage ): bool {
		if ( 'external' === $type && in_array( $f, array( 'stock_status', 'stock_quantity', 'manage_stock', 'low_stock_amount', 'backorders' ), true ) ) {
			return false;
		}
		if ( 'variation' === $type && in_array( $f, array( 'name', 'short_description', 'categories', 'tags' ), true ) ) {
			return false;
		}
		if ( null === $manage ) {
			return true; // What a new product gets is not changed.
		}
		if ( ! $manage && in_array( $f, array( 'backorders', 'low_stock_amount' ), true ) ) {
			return false;
		}
		return ! ( 'stock_status' === $f && ( $manage || 'variable' === $type ) );
	}

	/**
	 * Whether an existing product manages its stock after the row (the stock quantity and "manage stock" it writes).
	 *
	 * @param \WC_Product $existing Product.
	 * @param RowContext  $c        Row.
	 * @param string[]    $only     Allowed fields (empty = all).
	 * @return bool
	 */
	private static function manageAfter( \WC_Product $existing, RowContext $c, array $only ): bool {
		$set = array();
		foreach ( array( 'stock_quantity', 'manage_stock' ) as $f ) {
			$v = $c->value( $f );
			if ( $v->isSet() && ( ! $only || in_array( $f, $only, true ) ) ) {
				$set[ $f ] = 'manage_stock' === $f && FieldValue::CLEAR === $v->kind ? FieldValue::of( '0' ) : $v; // Written as "no".
			}
		}
		return (bool) ProductFields::stockAfter( $existing, $set )[0];
	}

	/**
	 * Warnings (P09-FR-010).
	 *
	 * @param RowPlan          $plan     Plan.
	 * @param RowContext       $c        Row.
	 * @param \WC_Product|null $existing Existing product.
	 * @param string           $type     Type.
	 * @return void
	 */
	private function warnings( RowPlan $plan, RowContext $c, ?\WC_Product $existing, string $type ): void {
		if ( ! $existing && 0 === $c->id() && '' === $c->sku() ) {
			$plan->warnings[] = Issue::warning( 'no_key_create' );
		}
		if ( ! $existing && 'variable' !== $type && FieldValue::VALUE !== $c->value( 'regular_price' )->kind && FieldValue::VALUE !== $c->value( 'sale_price' )->kind ) {
			$plan->warnings[] = Issue::warning( 'empty_price' );
		}
		$reg  = $c->value( 'regular_price' );
		$sale = $c->value( 'sale_price' );
		if ( FieldValue::VALUE === $sale->kind ) {
			$regular = FieldValue::VALUE === $reg->kind ? (string) $reg->value : ( $existing ? (string) $existing->get_regular_price( 'edit' ) : '' );
			if ( '' !== $regular && is_numeric( $regular ) && (float) $sale->value > (float) $regular ) {
				$plan->warnings[] = Issue::warning( 'sale_gt_regular' );
			}
		}
	}
}
