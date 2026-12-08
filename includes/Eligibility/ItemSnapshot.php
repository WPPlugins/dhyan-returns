<?php
/**
 * Plain copy of one order line, as far as eligibility is concerned.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Eligibility;

use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * One order line, copied out of WooCommerce so the rules need no WordPress.
 *
 * For a variation, `product_id` is the variation's ID and `parent_id` the
 * variable product's ID (0 for a simple product); `category_ids` and
 * `tag_ids` are those of the parent product.
 */
final class ItemSnapshot {

	/**
	 * WooCommerce order item ID.
	 *
	 * @var int
	 */
	private int $item_id;

	/**
	 * Product (or variation) ID, 0 if the product no longer exists.
	 *
	 * @var int
	 */
	private int $product_id;

	/**
	 * Parent product ID for a variation, otherwise 0.
	 *
	 * @var int
	 */
	private int $parent_id;

	/**
	 * Category IDs (including parent categories).
	 *
	 * @var int[]
	 */
	private array $category_ids;

	/**
	 * Tag IDs.
	 *
	 * @var int[]
	 */
	private array $tag_ids;

	/**
	 * Quantity ordered.
	 *
	 * @var int
	 */
	private int $qty;

	/**
	 * Quantity already refunded through WooCommerce (positive number).
	 *
	 * @var int
	 */
	private int $qty_refunded;

	/**
	 * Quantity in requests that are neither rejected nor cancelled.
	 *
	 * @var int
	 */
	private int $qty_in_open_requests;

	/**
	 * Whether the line is a product line (not a fee, shipping or similar).
	 *
	 * @var bool
	 */
	private bool $is_product_line;

	/**
	 * Constructor.
	 *
	 * @param int   $item_id              Order item ID (positive).
	 * @param int   $product_id           Product or variation ID.
	 * @param int   $parent_id            Parent product ID, 0 if none.
	 * @param int[] $category_ids         Category IDs.
	 * @param int[] $tag_ids              Tag IDs.
	 * @param int   $qty                  Quantity ordered.
	 * @param int   $qty_refunded         Quantity refunded (positive).
	 * @param int   $qty_in_open_requests Quantity in requests that are not rejected or cancelled.
	 * @param bool  $is_product_line      Whether this is a product line.
	 * @throws InvalidArgumentException When an ID is not positive/non-negative or a quantity is negative.
	 */
	public function __construct(
		int $item_id,
		int $product_id,
		int $parent_id,
		array $category_ids,
		array $tag_ids,
		int $qty,
		int $qty_refunded,
		int $qty_in_open_requests,
		bool $is_product_line = true
	) {
		if ( $item_id < 1 ) {
			throw new InvalidArgumentException( 'Item ID must be positive.' );
		}
		if ( $product_id < 0 || $parent_id < 0 ) {
			throw new InvalidArgumentException( 'Product IDs must not be negative.' );
		}
		if ( $qty < 0 || $qty_refunded < 0 || $qty_in_open_requests < 0 ) {
			throw new InvalidArgumentException( 'Quantities must not be negative.' );
		}

		$this->item_id              = $item_id;
		$this->product_id           = $product_id;
		$this->parent_id            = $parent_id;
		$this->category_ids         = array_values( array_map( 'intval', $category_ids ) );
		$this->tag_ids              = array_values( array_map( 'intval', $tag_ids ) );
		$this->qty                  = $qty;
		$this->qty_refunded         = $qty_refunded;
		$this->qty_in_open_requests = $qty_in_open_requests;
		$this->is_product_line      = $is_product_line;
	}

	/**
	 * Order item ID.
	 */
	public function get_item_id(): int {
		return $this->item_id;
	}

	/**
	 * Product or variation ID.
	 */
	public function get_product_id(): int {
		return $this->product_id;
	}

	/**
	 * Parent product ID (0 for a simple product).
	 */
	public function get_parent_id(): int {
		return $this->parent_id;
	}

	/**
	 * Category IDs.
	 *
	 * @return int[]
	 */
	public function get_category_ids(): array {
		return $this->category_ids;
	}

	/**
	 * Tag IDs.
	 *
	 * @return int[]
	 */
	public function get_tag_ids(): array {
		return $this->tag_ids;
	}

	/**
	 * Quantity ordered.
	 */
	public function get_qty(): int {
		return $this->qty;
	}

	/**
	 * Quantity refunded.
	 */
	public function get_qty_refunded(): int {
		return $this->qty_refunded;
	}

	/**
	 * Quantity in requests that are not rejected or cancelled.
	 */
	public function get_qty_in_open_requests(): int {
		return $this->qty_in_open_requests;
	}

	/**
	 * Whether this is a product line.
	 */
	public function is_product_line(): bool {
		return $this->is_product_line;
	}
}
