<?php
/**
 * Outcome of an eligibility check.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Eligibility;

use DateTimeImmutable;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * Whether an order may be returned and, line by line, how much.
 *
 * Order-level and line-level answers are separate: a line can be eligible in
 * an order whose window has closed. Callers that only want one answer use
 * `get_returnable_qty()`, which combines both.
 *
 * @api Stable within extension API 1 (returned by Api\Api since 1.1.0).
 */
final class EligibilityResult {

	public const ORDER_OK             = '';
	public const ORDER_DISABLED       = 'disabled';
	public const ORDER_STATUS         = 'status';
	public const ORDER_WINDOW_EXPIRED = 'window_expired';
	public const ORDER_NO_ITEMS       = 'no_items';

	/**
	 * Whether the order as a whole may be returned.
	 *
	 * @var bool
	 */
	private bool $order_eligible;

	/**
	 * One of the ORDER_* constants; empty exactly when the order is eligible.
	 *
	 * @var string
	 */
	private string $order_reason;

	/**
	 * Last moment of the window (UTC), null when there is no time limit.
	 *
	 * @var DateTimeImmutable|null
	 */
	private ?DateTimeImmutable $window_ends_at;

	/**
	 * Lines by order item ID.
	 *
	 * @var array<int, ItemEligibility>
	 */
	private array $items;

	/**
	 * Constructor.
	 *
	 * @param bool                     $order_eligible Whether the order may be returned.
	 * @param string                   $order_reason   ORDER_* constant, empty exactly when eligible.
	 * @param DateTimeImmutable|null   $window_ends_at End of the window (UTC) or null.
	 * @param array<int|string, mixed> $items          Lines keyed by order item ID; every value must be an ItemEligibility (checked, because add-ons build results too).
	 * @throws InvalidArgumentException When the reason is unknown, does not match $order_eligible, or an item is invalid.
	 */
	public function __construct( bool $order_eligible, string $order_reason, ?DateTimeImmutable $window_ends_at, array $items ) {
		if ( ! in_array( $order_reason, self::order_reasons(), true ) ) {
			throw new InvalidArgumentException( 'Unknown order reason.' );
		}
		$has_no_reason = self::ORDER_OK === $order_reason;
		if ( $has_no_reason !== $order_eligible ) {
			throw new InvalidArgumentException( 'An order is eligible exactly when it has no reason.' );
		}

		$clean = array();
		foreach ( $items as $item_id => $item ) {
			if ( ! $item instanceof ItemEligibility ) {
				throw new InvalidArgumentException( 'Items must be ItemEligibility objects.' );
			}
			$clean[ (int) $item_id ] = $item;
		}

		$this->order_eligible = $order_eligible;
		$this->order_reason   = $order_reason;
		$this->window_ends_at = $window_ends_at;
		$this->items          = $clean;
	}

	/**
	 * All order reasons, including the empty one.
	 *
	 * @return string[]
	 */
	public static function order_reasons(): array {
		return array( self::ORDER_OK, self::ORDER_DISABLED, self::ORDER_STATUS, self::ORDER_WINDOW_EXPIRED, self::ORDER_NO_ITEMS );
	}

	/**
	 * Whether the order as a whole may be returned.
	 */
	public function is_order_eligible(): bool {
		return $this->order_eligible;
	}

	/**
	 * Why the order may not be returned (empty when it may).
	 */
	public function get_order_reason(): string {
		return $this->order_reason;
	}

	/**
	 * Last moment of the return window (UTC); null when there is no time limit.
	 */
	public function get_window_ends_at(): ?DateTimeImmutable {
		return $this->window_ends_at;
	}

	/**
	 * Lines by order item ID.
	 *
	 * @return array<int, ItemEligibility>
	 */
	public function get_items(): array {
		return $this->items;
	}

	/**
	 * One line, or null when the order has no such line.
	 *
	 * @param int $item_id Order item ID.
	 */
	public function get_item( int $item_id ): ?ItemEligibility {
		return $this->items[ $item_id ] ?? null;
	}

	/**
	 * How many units of a line can be requested right now.
	 *
	 * 0 unless the order is eligible, the line exists and the line is eligible.
	 * Request validation uses this, never the raw line quantity.
	 *
	 * @param int $item_id Order item ID.
	 */
	public function get_returnable_qty( int $item_id ): int {
		$item = $this->get_item( $item_id );

		if ( ! $this->order_eligible || null === $item || ! $item->is_eligible() ) {
			return 0;
		}

		return $item->get_max_qty();
	}

	/**
	 * Whether at least one unit can be requested right now.
	 */
	public function has_returnable_items(): bool {
		foreach ( array_keys( $this->items ) as $item_id ) {
			if ( $this->get_returnable_qty( $item_id ) > 0 ) {
				return true;
			}
		}

		return false;
	}
}
