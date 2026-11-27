<?php
/**
 * Executes a row plan with WooCommerce CRUD objects (P09-FR-003, FR-005, FR-007).
 *
 * @package Rotosix\CatalogRelay
 */

namespace Rotosix\CatalogRelay\Pipeline;

use Rotosix\CatalogRelay\Images\ImageQueue;
use Rotosix\CatalogRelay\Job\JobParams;
use Rotosix\CatalogRelay\Job\RollbackService;
use Rotosix\CatalogRelay\Ledger\CreatedAdapter;
use Rotosix\CatalogRelay\Ledger\PriceAdapter;
use Rotosix\CatalogRelay\Ledger\ProductSnapshot;
use Rotosix\CatalogRelay\Ledger\StatusAdapter;
use Rotosix\CatalogRelay\Ledger\StockAdapter;
use Rotosix\CatalogRelay\Mapping\FieldValue;
use Rotosix\CatalogRelay\Vendor\Core\Jobs\Job;
use Rotosix\CatalogRelay\Vendor\Core\Ledger\AdapterRegistry;
use Rotosix\CatalogRelay\Vendor\Core\Ledger\Batch;
use Rotosix\CatalogRelay\Vendor\Core\Ledger\Ledger;
use Rotosix\CatalogRelay\Vendor\Core\Loader\Container;
use Rotosix\CatalogRelay\Vendor\Core\Testing\FaultInjector;

/**
 * Products are only written through WC_Product_* objects and wc_update_product_stock(): never with direct post or meta
 * queries. A new product is created in one transaction together with its row key and its ledger registration; an update is
 * wrapped in one write-ahead snapshot per field group (price, stock, status) that really changes.
 */
final class ProductWriter {

	const GROUP_ADAPTERS = array(
		'price'  => PriceAdapter::ID,
		'stock'  => StockAdapter::ID,
		'status' => StatusAdapter::ID,
	);

	/**
	 * Ledger batches of the import of a job (job id => batch ids).
	 *
	 * @var array<int,int[]>
	 */
	private static $chains = array();

	/**
	 * Apply a plan.
	 *
	 * @param RowPlan    $plan Plan.
	 * @param RowContext $c    Row.
	 * @param JobParams  $p    Params.
	 * @param Job        $job  Job.
	 * @return RowResult
	 */
	public function apply( RowPlan $plan, RowContext $c, JobParams $p, Job $job ): RowResult {
		// Replay safety: a row that created its product before the process died or threw is recognised by its row key,
		// whatever the plan now says (the planner may find that product itself, by its SKU).
		$dupe = $c->replay ? RowKey::find( $c->rowKey, $p->rootStarted() ) : 0; // meta_value has no index: look only when the row is a replay.
		if ( $dupe > 0 ) {
			return $this->created( $plan, $c, $p, $job, $dupe );
		}
		switch ( $plan->kind ) {
			case RowPlan::SKIP:
				return RowResult::skipped( $plan->code, $plan->detail );
			case RowPlan::FAIL:
				return RowResult::failed( $plan->code, $plan->detail );
			case RowPlan::UNCHANGED:
				if ( $plan->product ) {
					self::finalizeLanded( $p, $job, (int) $plan->product->get_id() );
				}
				$r           = RowResult::of( RowResult::UNCHANGED, $plan->product ? (int) $plan->product->get_id() : 0, $plan->product && $plan->product->is_type( 'variation' ) ? (int) $plan->product->get_parent_id() : 0 );
				$r->warnings = $plan->warnings;
				return $r;
			case RowPlan::CREATE:
				return $this->create( $plan, $c, $p, $job );
		}
		return $this->update( $plan, $c, $p, $job );
	}

	/**
	 * Batch of the job (null for a job without ledger).
	 *
	 * @param JobParams $p Params.
	 * @return Batch|null
	 */
	private function batch( JobParams $p ): ?Batch {
		return $p->batchId() > 0 ? Ledger::batchFor( Container::requireCurrent(), $p->batchId() ) : null;
	}

	/**
	 * Create a product or variation.
	 *
	 * @param RowPlan    $plan Plan.
	 * @param RowContext $c    Row.
	 * @param JobParams  $p    Params.
	 * @param Job        $job  Job.
	 * @return RowResult
	 */
	private function create( RowPlan $plan, RowContext $c, JobParams $p, Job $job ): RowResult {
		$d       = Container::requireCurrent();
		$product = $this->newProduct( $plan->type );
		if ( 'variation' === $plan->type ) {
			$product->set_parent_id( $plan->parentId );
			$values = $this->variationValues( $plan, $plan->parentId );
			if ( $values ) {
				$product->set_attributes( $values );
			}
			if ( ! isset( $plan->set['status'] ) ) {
				$product->set_status( 'publish' );
			}
		} elseif ( $plan->attrsChanged ) {
			$product->set_attributes( AttributeBuilder::build( $c, 'variable' === $plan->type ) );
			$this->setDefaults( $product, $c );
		}
		$this->applyFields( $product, $plan->set );
		$product->update_meta_data( RowKey::META, $c->rowKey );
		$batch = $this->batch( $p );
		$id    = (int) Tx::run(
			function () use ( $product, $batch, $d, $c ) {
				// WooCommerce's REST-only SKU lock refuses a SKU that a trashed product still holds in its lookup table: a
				// chunk advanced from the import page (a REST request) must write what Action Scheduler and WP-CLI write.
				// The importer serializes its own writes (one writing job at a time, SKUs repeated in the file refused).
				add_filter( 'wc_product_pre_lock_on_sku', array( __CLASS__, 'skipSkuLock' ) );
				try {
					$new = (int) $product->save();
				} finally {
					remove_filter( 'wc_product_pre_lock_on_sku', array( __CLASS__, 'skipSkuLock' ) );
				}
				if ( $new < 1 ) {
					// WooCommerce drops the error of a refused wp_insert_post() (a value too long for its column, a plugin
					// refusing the post) and returns id 0: the row fails instead of being reported created.
					throw new \WC_Data_Exception( 'catalogrelay_create_failed', 'The product could not be saved.' );
				}
				FaultInjector::at(
					$d,
					'p09.in_tx',
					array(
						'row'     => $c->row,
						'product' => $new,
					)
				);
				if ( $batch ) {
					CreatedAdapter::markCreating( $new );
					Ledger::guardedWrite(
						$batch,
						CreatedAdapter::ID,
						(string) $new,
						static function () use ( $new ) {
							CreatedAdapter::unmarkCreating( $new );
						}
					);
				}
				Tx::assertHas( $new );
				return $new;
			}
		);
		FaultInjector::at(
			$d,
			'p09.after_commit',
			array(
				'row'     => $c->row,
				'product' => $id,
			)
		);
		$this->afterWrite( $plan, $c, $job, $id, $plan->parentId );
		$r           = RowResult::of( RowResult::CREATED, $id, $plan->parentId );
		$r->fields   = $plan->fieldNames();
		$r->warnings = $plan->warnings;
		return $r;
	}

	/**
	 * The row created its product in an earlier attempt: finish it as that attempt would have (images, parent sync).
	 *
	 * @param RowPlan    $plan Plan of this attempt.
	 * @param RowContext $c    Row.
	 * @param JobParams  $p    Params.
	 * @param Job        $job  Job.
	 * @param int        $id   Product the row created.
	 * @return RowResult
	 */
	private function created( RowPlan $plan, RowContext $c, JobParams $p, Job $job, int $id ): RowResult {
		self::registerCreated( $p, $id );
		$prod   = Fresh::product( $id );
		$parent = $prod && $prod->is_type( 'variation' ) ? (int) $prod->get_parent_id() : 0;
		if ( RowPlan::CREATE !== $plan->kind ) {
			// Planned against the product itself (skip, unchanged or update): the creation's images are the row's images.
			$images       = $c->value( 'images' );
			$plan->images = FieldValue::VALUE === $images->kind ? RowParser::splitList( (string) $images->value ) : array();
		}
		$this->afterWrite( $plan, $c, $job, $id, $parent );
		$r           = RowResult::of( RowResult::CREATED, $id, $parent );
		$r->warnings = $plan->warnings;
		return $r;
	}

	/**
	 * Update an existing product.
	 *
	 * @param RowPlan    $plan Plan.
	 * @param RowContext $c    Row.
	 * @param JobParams  $p    Params.
	 * @param Job        $job  Job.
	 * @return RowResult
	 */
	private function update( RowPlan $plan, RowContext $c, JobParams $p, Job $job ): RowResult {
		$d       = Container::requireCurrent();
		$product = $plan->product;
		if ( ! $product ) {
			return RowResult::failed( 'id_not_found', 'id' );
		}
		$id     = (int) $product->get_id();
		$parent = $product->is_type( 'variation' ) ? (int) $product->get_parent_id() : 0;
		$batch  = $this->batch( $p );
		$groups = array();
		foreach ( array_keys( $plan->set ) as $f ) {
			$g = ProductFields::group( $f );
			if ( '' !== $g ) {
				$groups[ $g ] = true;
			}
		}
		self::finalizeLanded( $p, $job, $id );
		$write_needed = (bool) $plan->set || $plan->attrsChanged;
		if ( $write_needed || $plan->parentAdd || $plan->parentFlag ) {
			$this->prepareUpdate( $product, $plan, $c ); // Only the parent gains a value or flag: the variation itself is not saved.
		}
		$stock_marker = $batch && $batch->snapshots && isset( $groups['stock'] ) ? $batch->id : 0;
		$save         = function () use ( $product, $plan, $d, $c, $id, $write_needed, $stock_marker ) {
			FaultInjector::at(
				$d,
				'p09.after_capture',
				array(
					'row'     => $c->row,
					'product' => $id,
				)
			);
			if ( $write_needed ) {
				$this->applyFields( $product, $plan->set );
				if ( $stock_marker > 0 ) {
					$product->update_meta_data( StockAdapter::MARKER, (string) $stock_marker );
				}
				ProductSnapshot::forget(); // The post-write states are read after the save.
				$product->save();
			}
			FaultInjector::at(
				$d,
				'p09.after_save_before_ledger_post',
				array(
					'row'     => $c->row,
					'product' => $id,
				)
			);
		};
		if ( $batch && $groups ) {
			if ( isset( $groups['stock'] ) ) {
				list( $manage, $qty ) = ProductFields::stockAfter( $product, $plan->set );
				StockAdapter::plan( $id, $manage, $qty );
			}
			$fn = $save;
			foreach ( array_keys( $groups ) as $g ) {
				$inner = $fn;
				$adapt = self::GROUP_ADAPTERS[ $g ];
				$fn    = static function () use ( $batch, $adapt, $id, $inner ) {
					Ledger::guardedWrite( $batch, $adapt, (string) $id, $inner );
				};
			}
			ProductSnapshot::memoize( true ); // One read of the product for the snapshots, one for the post-write states.
			try {
				$fn();
			} finally {
				ProductSnapshot::memoize( false );
			}
			$left = isset( $groups['stock'] ) ? StockAdapter::takePlan( $id ) : null;
			if ( $left && $batch->snapshots && ( isset( $plan->set['stock_quantity'] ) || isset( $plan->set['manage_stock'] ) ) ) {
				// The stock snapshot of this product was taken earlier in the batch (an earlier row, or an interrupted attempt
				// of this one): the rollback moves the stock by (value before the batch - value written), so it needs the value
				// this write made. A write that leaves the quantity alone (backorders, stock status) keeps the value recorded:
				// the quantity now may already be lower by the orders placed since.
				Ledger::amendSnapshot(
					$batch,
					StockAdapter::ID,
					(string) $id,
					array(
						'after_manage' => (bool) $left['manage'],
						'after_qty'    => $left['qty'],
					)
				);
			}
		} else {
			$save();
		}
		$this->afterWrite( $plan, $c, $job, $id, $parent );
		$r           = RowResult::of( RowResult::UPDATED, $id, $parent );
		$r->fields   = $plan->fieldNames();
		$r->warnings = $plan->warnings;
		return $r;
	}

	/**
	 * Attribute changes of an update (before the snapshots are taken is fine: attributes are not rolled back).
	 *
	 * @param \WC_Product $product Product.
	 * @param RowPlan     $plan    Plan.
	 * @param RowContext  $c       Row.
	 * @return void
	 */
	private function prepareUpdate( \WC_Product $product, RowPlan $plan, RowContext $c ): void {
		if ( $product->is_type( 'variation' ) ) {
			$values = $this->variationValues( $plan, (int) $product->get_parent_id() );
			if ( $values ) {
				$attrs = (array) $product->get_attributes( 'edit' );
				foreach ( $values as $k => $v ) {
					$attrs[ $k ] = $v; // Not array_merge(): it renumbers a numeric key (an attribute named "2024").
				}
				$product->set_attributes( $attrs );
			}
		} elseif ( $plan->attrsChanged ) {
			$product->set_attributes( AttributeBuilder::build( $c, $product->is_type( 'variable' ), $product ) );
			$this->setDefaults( $product, $c );
		}
	}

	/**
	 * Default attributes of a variable product row (when the row names any).
	 *
	 * @param \WC_Product $product Product.
	 * @param RowContext  $c       Row.
	 * @return void
	 */
	private function setDefaults( \WC_Product $product, RowContext $c ): void {
		$defaults = $product->is_type( 'variable' ) ? AttributeBuilder::defaults( $c ) : null;
		if ( null !== $defaults ) {
			$product->set_default_attributes( $defaults );
		}
	}

	/**
	 * Attribute values of a variation row. The parent gains the values the row adds and makes the attributes it uses
	 * variation attributes first, as WooCommerce's importer does: WooCommerce builds (and on every read rebuilds) the
	 * variation's name from the parent's variation attributes.
	 *
	 * @param RowPlan $plan     Plan.
	 * @param int     $parentId Parent id.
	 * @return array Key => value.
	 */
	private function variationValues( RowPlan $plan, int $parentId ): array {
		$parent = ( $plan->parentAdd || $plan->parentFlag ) && $parentId > 0 ? Fresh::product( $parentId ) : null;
		if ( ! $parent ) {
			return $plan->varAttrs;
		}
		AttributeBuilder::addOptions( $parent, $plan->parentAdd, $plan->parentFlag );
		return $plan->parentAdd ? AttributeBuilder::variationValues( $parent, $plan->parentAdd, $plan->varAttrs ) : $plan->varAttrs;
	}

	/**
	 * Ledger batches of the import a job belongs to: the import's and its retries' (cached per job).
	 *
	 * @param JobParams $p   Params.
	 * @param Job       $job Job.
	 * @return int[]
	 */
	private static function chain( JobParams $p, Job $job ): array {
		if ( ! isset( self::$chains[ $job->id ] ) ) {
			$root                     = $p->retryOf();
			$batches                  = $root > 0 ? RollbackService::chain( $root ) : array();
			$batches[]                = $p->batchId();
			self::$chains[ $job->id ] = array_values( array_unique( array_filter( array_map( 'intval', $batches ) ) ) );
		}
		return self::$chains[ $job->id ];
	}

	/**
	 * Finish the ledger rows of a product whose write landed without its post-write state being recorded: an earlier
	 * attempt (of this row or another row of the file, in this batch or an earlier batch of the import and its retries)
	 * saved the product, then died or threw. Their post-write state is the product as it is now, so the rollback restores
	 * it instead of calling the import's own change a conflict. A row whose object still matches its snapshot stays
	 * "captured": its write never happened, the rollback leaves the object as it is.
	 *
	 * @param JobParams $p   Params.
	 * @param Job       $job Job.
	 * @param int       $id  Product.
	 * @return void
	 */
	private static function finalizeLanded( JobParams $p, Job $job, int $id ): void {
		global $wpdb;
		$batches = $p->batchId() > 0 ? self::chain( $p, $job ) : array();
		if ( ! $batches || $id < 1 ) {
			return;
		}
		$in   = implode( ', ', array_fill( 0, count( $batches ), '%d' ) );
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT batch_id, adapter, snapshot_fp FROM %i WHERE adapter IN (%s, %s, %s) AND object_ref = %s AND state = 'captured' AND batch_id IN ($in)", array_merge( array( $wpdb->prefix . 'catalogrelay_ledger', PriceAdapter::ID, StockAdapter::ID, StatusAdapter::ID, (string) $id ), $batches ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders generated from a list.
		if ( ! $rows ) {
			return;
		}
		$d = Container::requireCurrent();
		foreach ( $rows as $row ) {
			$adapter = AdapterRegistry::get( $d, (string) $row['adapter'] );
			$current = $adapter ? $adapter->fingerprint( (string) $id ) : null;
			if ( null === $current || $current === (string) $row['snapshot_fp'] ) {
				continue;
			}
			$batch = Ledger::batchFor( $d, (int) $row['batch_id'] );
			if ( ! $batch || ! in_array( $batch->status, array( 'open', 'committed' ), true ) || $batch->isExpired() ) {
				continue; // An earlier batch that no longer takes writes keeps its row as it is.
			}
			// guardedWrite() on a "captured" row keeps the snapshot and only records the post-write fingerprint.
			Ledger::guardedWrite( $batch, (string) $row['adapter'], (string) $id, '__return_null' );
		}
	}

	/**
	 * Register a product the row created without its ledger registration (tables that cannot be rolled back, or an
	 * implicit commit inside the transaction, and a process that died before the registration): the rollback must
	 * still remove it. Nothing happens when the import or one of its retries registered it.
	 *
	 * @param JobParams $p  Params.
	 * @param int       $id Product.
	 * @return void
	 */
	public static function registerCreated( JobParams $p, int $id ): void {
		global $wpdb;
		$batch = $p->batchId() > 0 && $id > 0 ? Ledger::batchFor( Container::requireCurrent(), $p->batchId() ) : null;
		if ( ! $batch || ! $batch->snapshots ) {
			return;
		}
		$root    = $p->retryOf();
		$batches = array_values( array_unique( array_merge( $root > 0 ? RollbackService::chain( $root ) : array(), array( $batch->id ) ) ) );
		$in      = implode( ', ', array_fill( 0, count( $batches ), '%d' ) );
		$known   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE adapter = %s AND object_ref = %s AND batch_id IN ($in)", array_merge( array( $wpdb->prefix . 'catalogrelay_ledger', CreatedAdapter::ID, (string) $id ), $batches ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders generated from a list.
		if ( $known > 0 ) {
			return;
		}
		CreatedAdapter::markCreating( $id );
		Ledger::guardedWrite(
			$batch,
			CreatedAdapter::ID,
			(string) $id,
			static function () use ( $id ) {
				CreatedAdapter::unmarkCreating( $id );
			}
		);
	}

	/**
	 * Short-circuit WooCommerce's SKU lock (filter wc_product_pre_lock_on_sku, only around the importer's own create).
	 *
	 * @return bool
	 */
	public static function skipSkuLock(): bool {
		return true;
	}

	/**
	 * Steps after a product was written: images, parent sync.
	 *
	 * @param RowPlan    $plan   Plan.
	 * @param RowContext $c      Row.
	 * @param Job        $job    Job.
	 * @param int        $id     Product id.
	 * @param int        $parent Parent id.
	 * @return void
	 */
	private function afterWrite( RowPlan $plan, RowContext $c, Job $job, int $id, int $parent ): void {
		// Bulk mode suspends WordPress' own post cache invalidation: drop the stale objects of what was just written.
		foreach ( array_filter( array( $id, $parent ) ) as $cached ) {
			wp_cache_delete( $cached, 'posts' );
			wp_cache_delete( $cached, 'post_meta' );
		}
		if ( $parent > 0 ) {
			ParentSync::flush( $parent );
			ParentSync::mark( $parent );
		} else {
			ParentSync::flush();
		}
		if ( $plan->images ) {
			// Kept on the import a retry belongs to, like the row's warnings: its job page offers "retry images".
			$root = JobParams::of( $job )->retryOf();
			ImageQueue::enqueueAt( $root > 0 ? $root : $job->id, $c->row, $c->offset, $id, $plan->images );
		}
	}

	/**
	 * Write the fields of a plan to a product object (no save).
	 *
	 * @param \WC_Product $product Product.
	 * @param array       $set     Field => FieldValue.
	 * @return void
	 */
	private function applyFields( \WC_Product $product, array $set ): void {
		foreach ( $set as $field => $value ) {
			if ( ! $value instanceof FieldValue ) {
				continue;
			}
			if ( ProductFields::isTermField( (string) $field ) ) {
				ProductFields::applyTerms( $product, (string) $field, $value );
			} else {
				ProductFields::apply( $product, (string) $field, $value, $set );
			}
		}
	}

	/**
	 * New product object of a type.
	 *
	 * @param string $type Type.
	 * @return \WC_Product
	 */
	private function newProduct( string $type ): \WC_Product {
		switch ( $type ) {
			case 'variable':
				return new \WC_Product_Variable();
			case 'variation':
				return new \WC_Product_Variation();
			case 'external':
				return new \WC_Product_External();
		}
		return new \WC_Product_Simple();
	}
}
