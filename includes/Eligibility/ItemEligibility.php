<?php
/**
 * Eligibility of one order line.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Eligibility;

use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * Whether an order line may be returned, how many units, and why not.
 *
 * @api Stable within extension API 1 (returned by Api\Api since 1.1.0).
 */
final class ItemEligibility {

	public const REASON_NONE           = '';
	public const REASON_FINAL_SALE     = 'final_sale';
	public const REASON_FULLY_RETURNED = 'fully_returned';
	public const REASON_NOT_A_PRODUCT  = 'not_a_product';

	/**
	 * The return period of this item has ended (since 1.1.0). The plugin's
	 * own rules never set it (its window is per order); an extension may set
	 * it through `dhyan_returns_eligibility` for per-item windows.
	 */
	public const REASON_WINDOW_EXPIRED = 'window_expired';

	/**
	 * Whether the line can be returned (it may still be blocked at order level).
	 *
	 * @var bool
	 */
	private bool $eligible;

	/**
	 * Ordered quantity minus refunded minus quantity in open requests, never below 0.
	 *
	 * @var int
	 */
	private int $max_qty;

	/**
	 * One of the REASON_* constants; empty when eligible.
	 *
	 * @var string
	 */
	private string $reason;

	/**
	 * Constructor.
	 *
	 * @param bool   $eligible Whether the line can be returned.
	 * @param int    $max_qty  Remaining quantity.
	 * @param string $reason   REASON_* constant, empty exactly when eligible.
	 * @throws InvalidArgumentException When the reason is unknown, does not match $eligible, or the quantity is negative.
	 */
	public function __construct( bool $eligible, int $max_qty, string $reason = self::REASON_NONE ) {
		if ( ! in_array( $reason, self::reasons(), true ) ) {
			throw new InvalidArgumentException( 'Unknown item reason.' );
		}
		$has_no_reason = self::REASON_NONE === $reason;
		if ( $has_no_reason !== $eligible ) {
			throw new InvalidArgumentException( 'An item is eligible exactly when it has no reason.' );
		}
		if ( $max_qty < 0 ) {
			throw new InvalidArgumentException( 'Quantity must not be negative.' );
		}

		$this->eligible = $eligible;
		$this->max_qty  = $max_qty;
		$this->reason   = $reason;
	}

	/**
	 * All reasons, including the empty one.
	 *
	 * @return string[]
	 */
	public static function reasons(): array {
		return array( self::REASON_NONE, self::REASON_FINAL_SALE, self::REASON_FULLY_RETURNED, self::REASON_NOT_A_PRODUCT, self::REASON_WINDOW_EXPIRED );
	}

	/**
	 * Whether the line can be returned.
	 */
	public function is_eligible(): bool {
		return $this->eligible;
	}

	/**
	 * Remaining quantity by arithmetic (see class description).
	 */
	public function get_max_qty(): int {
		return $this->max_qty;
	}

	/**
	 * Reason the line is not eligible.
	 */
	public function get_reason(): string {
		return $this->reason;
	}
}
