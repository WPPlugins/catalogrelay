<?php
/**
 * A planned operation.
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Plan;

use Rotosix\CatalogRelay\Vendor\Core\Jobs\ItemKey;

/**
 * Object reference, field changes (before/after), risk and the pre-state fingerprint.
 */
final class PlanOp {

	/**
	 * Operation type (40 characters).
	 *
	 * @var string
	 */
	public $opType;

	/**
	 * Object reference (128 characters).
	 *
	 * @var string
	 */
	public $objectRef;

	/**
	 * List of {field, before, after}.
	 *
	 * @var array
	 */
	public $changes;

	/**
	 * Snapshot adapter id used for the fingerprint check and by the applier ('' = none).
	 *
	 * @var string
	 */
	public $adapter = '';

	/**
	 * Risk level (0 = none).
	 *
	 * @var int
	 */
	public $riskLevel = 0;

	/**
	 * Risk tags.
	 *
	 * @var string[]
	 */
	public $riskTags = array();

	/**
	 * Fingerprint of the object when the plan was made ('' = no precondition, Fingerprint::ABSENT = the object did not exist).
	 *
	 * @var string
	 */
	public $preFp = '';

	/**
	 * Key unique within the plan (also the execution item key).
	 *
	 * @var string
	 */
	public $opKey;

	/**
	 * Constructor.
	 *
	 * @param string $opType    Type.
	 * @param string $objectRef Object reference.
	 * @param array  $changes   Changes.
	 * @param array  $opts      adapter, risk_level, risk_tags (array|string), pre_fp, op_key.
	 */
	public function __construct( string $opType, string $objectRef, array $changes = array(), array $opts = array() ) {
		$this->opType    = mb_substr( $opType, 0, 40, 'UTF-8' ); // Characters (the column widths): a byte cut could split one, and wpdb refuses invalid UTF-8.
		$this->objectRef = mb_substr( $objectRef, 0, 128, 'UTF-8' );
		$this->changes   = array_values( $changes );
		$this->adapter   = mb_substr( (string) ( $opts['adapter'] ?? '' ), 0, 40, 'UTF-8' );
		$this->riskLevel = (int) ( $opts['risk_level'] ?? 0 );
		$tags            = $opts['risk_tags'] ?? array();
		$tags            = is_array( $tags ) ? $tags : array_filter( explode( ',', (string) $tags ) );
		$tags            = array_values( array_unique( array_map( 'strval', $tags ) ) );
		sort( $tags );
		$this->riskTags = $tags;
		$this->preFp    = (string) ( $opts['pre_fp'] ?? '' );
		$this->opKey    = isset( $opts['op_key'] ) ? ItemKey::of( (string) $opts['op_key'] ) : ItemKey::of( $this->opType . ':' . $this->adapter . ':' . $this->objectRef );
	}

	/**
	 * Risk tags as stored.
	 *
	 * @return string
	 */
	public function riskTagString(): string {
		return mb_substr( implode( ',', $this->riskTags ), 0, 190, 'UTF-8' );
	}

	/**
	 * Operation hash.
	 *
	 * @return string
	 */
	public function opHash(): string {
		return Fingerprint::opHash( $this->opType, $this->adapter, $this->objectRef, $this->changes, $this->preFp, $this->riskTagString() );
	}

	/**
	 * Array form (job payloads).
	 *
	 * @return array
	 */
	public function toArray(): array {
		return array(
			'op_type'    => $this->opType,
			'object_ref' => $this->objectRef,
			'changes'    => $this->changes,
			'adapter'    => $this->adapter,
			'risk_level' => $this->riskLevel,
			'risk_tags'  => $this->riskTags,
			'pre_fp'     => $this->preFp,
			'op_key'     => $this->opKey,
		);
	}

	/**
	 * From the array form.
	 *
	 * @param array $a Array.
	 * @return self
	 */
	public static function fromArray( array $a ): self {
		return new self( (string) $a['op_type'], (string) $a['object_ref'], (array) ( $a['changes'] ?? array() ), $a );
	}

	/**
	 * From a plan_ops row.
	 *
	 * @param array $row Row.
	 * @return self
	 */
	public static function fromRow( array $row ): self {
		$changes = json_decode( (string) $row['changes_json'], true );
		return new self(
			(string) $row['op_type'],
			(string) $row['object_ref'],
			is_array( $changes ) ? $changes : array(),
			array(
				'adapter'    => $row['adapter'],
				'risk_level' => $row['risk_level'],
				'risk_tags'  => $row['risk_tags'],
				'pre_fp'     => $row['pre_fp'],
				'op_key'     => $row['op_key'],
			)
		);
	}
}
