<?php
/**
 * One order line in a request.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Domain;

use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * One row of `{prefix}dhyan_returns_request_items`.
 *
 * Plain PHP: no WordPress calls. Amounts are not stored; they are read from
 * the WooCommerce order line when needed.
 *
 * @api Stable within extension API 1 (returned by Api\Api since 1.1.0).
 */
final class RequestItem {

	private const REASON_MAX_LENGTH = 40;

	/**
	 * Row ID; 0 until inserted.
	 *
	 * @var int
	 */
	private int $id;

	/**
	 * Request row ID; 0 until the request is stored.
	 *
	 * @var int
	 */
	private int $request_id;

	/**
	 * WooCommerce order item ID.
	 *
	 * @var int
	 */
	private int $order_item_id;

	/**
	 * Product ID at the time of the request.
	 *
	 * @var int
	 */
	private int $product_id;

	/**
	 * Variation ID, 0 for a simple product.
	 *
	 * @var int
	 */
	private int $variation_id;

	/**
	 * Quantity requested (at least 1).
	 *
	 * @var int
	 */
	private int $qty;

	/**
	 * Reason slug (lowercase letters, digits, `_` and `-`), may be empty.
	 *
	 * @var string
	 */
	private string $reason_code;

	/**
	 * Customer comment.
	 *
	 * @var string
	 */
	private string $comment;

	/**
	 * Whether stock should be restored when the item is received.
	 *
	 * @var bool
	 */
	private bool $restock;

	/**
	 * Small extra data, stored as JSON.
	 *
	 * @var array<string, mixed>
	 */
	private array $data;

	/**
	 * Use create() or from_row().
	 *
	 * @param array<string, mixed> $row Row values.
	 * @throws InvalidArgumentException When a value is invalid.
	 */
	private function __construct( array $row ) {
		$this->id            = RowFormat::int( $row, 'id' );
		$this->request_id    = RowFormat::int( $row, 'request_id' );
		$this->order_item_id = RowFormat::int( $row, 'order_item_id' );
		$this->product_id    = RowFormat::int( $row, 'product_id' );
		$this->variation_id  = RowFormat::int( $row, 'variation_id' );
		$this->qty           = RowFormat::int( $row, 'qty' );
		$this->reason_code   = RowFormat::string( $row, 'reason_code' );
		$this->comment       = RowFormat::string( $row, 'comment' );
		$this->restock       = 0 !== RowFormat::int( $row, 'restock' );
		$this->data          = RowFormat::data( $row, 'data' );

		$this->validate();
	}

	/**
	 * A new, not yet stored item.
	 *
	 * @param int                  $order_item_id WooCommerce order item ID.
	 * @param int                  $product_id    Product ID.
	 * @param int                  $variation_id  Variation ID, 0 if none.
	 * @param int                  $qty           Quantity (at least 1).
	 * @param string               $reason_code   Reason slug.
	 * @param string               $comment       Customer comment.
	 * @param bool                 $restock       Restock when received.
	 * @param array<string, mixed> $data          Extra data.
	 * @throws InvalidArgumentException When a value is invalid.
	 */
	public static function create(
		int $order_item_id,
		int $product_id,
		int $variation_id,
		int $qty,
		string $reason_code = '',
		string $comment = '',
		bool $restock = false,
		array $data = array()
	): self {
		return new self(
			array(
				'id'            => 0,
				'request_id'    => 0,
				'order_item_id' => $order_item_id,
				'product_id'    => $product_id,
				'variation_id'  => $variation_id,
				'qty'           => $qty,
				'reason_code'   => $reason_code,
				'comment'       => $comment,
				'restock'       => $restock ? 1 : 0,
				'data'          => $data,
			)
		);
	}

	/**
	 * Build from a database row.
	 *
	 * @param array<string, mixed> $row Row as returned by $wpdb (ARRAY_A).
	 * @throws InvalidArgumentException When a value is invalid.
	 */
	public static function from_row( array $row ): self {
		return new self( $row );
	}

	/**
	 * Column values for the database.
	 *
	 * @return array{id: int, request_id: int, order_item_id: int, product_id: int, variation_id: int, qty: int, reason_code: string, comment: string, restock: int, data: string|null}
	 */
	public function to_row(): array {
		return array(
			'id'            => $this->id,
			'request_id'    => $this->request_id,
			'order_item_id' => $this->order_item_id,
			'product_id'    => $this->product_id,
			'variation_id'  => $this->variation_id,
			'qty'           => $this->qty,
			'reason_code'   => $this->reason_code,
			'comment'       => $this->comment,
			'restock'       => $this->restock ? 1 : 0,
			'data'          => RowFormat::encode_data( $this->data ),
		);
	}

	/**
	 * Record the row ID and request ID after insert.
	 *
	 * @param int $id         Row ID.
	 * @param int $request_id Request row ID.
	 * @throws InvalidArgumentException When the item already has an ID or an ID is not positive.
	 */
	public function assign_ids( int $id, int $request_id ): void {
		if ( 0 !== $this->id ) {
			throw new InvalidArgumentException( 'Item already has an ID.' );
		}
		if ( $id < 1 || $request_id < 1 ) {
			throw new InvalidArgumentException( 'IDs must be positive.' );
		}

		$this->id         = $id;
		$this->request_id = $request_id;
	}

	/**
	 * Row ID (0 until inserted).
	 */
	public function get_id(): int {
		return $this->id;
	}

	/**
	 * Request row ID.
	 */
	public function get_request_id(): int {
		return $this->request_id;
	}

	/**
	 * WooCommerce order item ID.
	 */
	public function get_order_item_id(): int {
		return $this->order_item_id;
	}

	/**
	 * Product ID.
	 */
	public function get_product_id(): int {
		return $this->product_id;
	}

	/**
	 * Variation ID.
	 */
	public function get_variation_id(): int {
		return $this->variation_id;
	}

	/**
	 * Quantity.
	 */
	public function get_qty(): int {
		return $this->qty;
	}

	/**
	 * Reason slug.
	 */
	public function get_reason_code(): string {
		return $this->reason_code;
	}

	/**
	 * Customer comment.
	 */
	public function get_comment(): string {
		return $this->comment;
	}

	/**
	 * Whether to restock when received.
	 */
	public function get_restock(): bool {
		return $this->restock;
	}

	/**
	 * Extra data.
	 *
	 * @return array<string, mixed>
	 */
	public function get_data(): array {
		return $this->data;
	}

	/**
	 * Check every value.
	 *
	 * @throws InvalidArgumentException When a value is invalid.
	 */
	private function validate(): void {
		if ( $this->id < 0 || $this->request_id < 0 || $this->product_id < 0 || $this->variation_id < 0 ) {
			throw new InvalidArgumentException( 'IDs must not be negative.' );
		}
		if ( $this->order_item_id < 1 ) {
			throw new InvalidArgumentException( 'Order item ID must be positive.' );
		}
		if ( $this->qty < 1 ) {
			throw new InvalidArgumentException( 'Quantity must be at least 1.' );
		}
		if ( strlen( $this->reason_code ) > self::REASON_MAX_LENGTH || 1 !== preg_match( '/^[a-z0-9_-]*\z/', $this->reason_code ) ) {
			throw new InvalidArgumentException( 'Invalid reason code.' );
		}
	}
}
