<?php
/**
 * One order line of a refund proposal.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Resolution;

use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * Quantity, line amount (excluding tax), tax per tax rate ID and the restock
 * choice for one WooCommerce order line. Amounts are decimal strings in the
 * order currency, already rounded to the store's price decimals.
 *
 * Plain PHP (no WordPress calls), immutable.
 *
 * @api Stable within extension API 1 (returned by Api\Api since 1.1.0).
 */
final class RefundLine {

	/**
	 * WooCommerce order item ID.
	 *
	 * @var int
	 */
	private int $order_item_id;

	/**
	 * Quantity to refund (0 or more).
	 *
	 * @var int
	 */
	private int $qty;

	/**
	 * Line amount excluding tax.
	 *
	 * @var string
	 */
	private string $refund_total;

	/**
	 * Tax per tax rate ID.
	 *
	 * @var array<int, string>
	 */
	private array $refund_tax;

	/**
	 * Whether the quantity goes back into stock.
	 *
	 * @var bool
	 */
	private bool $restock;

	/**
	 * Constructor.
	 *
	 * @param int                 $order_item_id WooCommerce order item ID.
	 * @param int                 $qty           Quantity (0 or more).
	 * @param string              $refund_total  Line amount excluding tax (decimal string, 0 or more).
	 * @param array<mixed, mixed> $refund_tax    Tax per tax rate ID (decimal strings, 0 or more); checked here, since a merchant form or a filter may supply it.
	 * @param bool                $restock       Restock the quantity.
	 * @throws InvalidArgumentException When a value is invalid.
	 */
	public function __construct( int $order_item_id, int $qty, string $refund_total, array $refund_tax = array(), bool $restock = false ) {
		if ( $order_item_id < 1 ) {
			throw new InvalidArgumentException( 'Order item ID must be positive.' );
		}
		if ( $qty < 0 ) {
			throw new InvalidArgumentException( 'Quantity must not be negative.' );
		}
		if ( ! self::is_amount( $refund_total ) ) {
			throw new InvalidArgumentException( 'Invalid line amount.' );
		}

		$taxes = array();
		foreach ( $refund_tax as $rate_id => $amount ) {
			if ( ! is_int( $rate_id ) || $rate_id < 1 || ! is_string( $amount ) || ! self::is_amount( $amount ) ) {
				throw new InvalidArgumentException( 'Invalid tax amount.' );
			}
			$taxes[ $rate_id ] = $amount;
		}
		ksort( $taxes );

		$this->order_item_id = $order_item_id;
		$this->qty           = $qty;
		$this->refund_total  = $refund_total;
		$this->refund_tax    = $taxes;
		$this->restock       = $restock;
	}

	/**
	 * Whether a string is a non-negative decimal amount (for example "12", "12.5", "0.00").
	 *
	 * @param string $amount Amount.
	 */
	public static function is_amount( string $amount ): bool {
		return 1 === preg_match( '/^\d{1,15}(?:\.\d{1,8})?\z/', $amount );
	}

	/**
	 * WooCommerce order item ID.
	 */
	public function get_order_item_id(): int {
		return $this->order_item_id;
	}

	/**
	 * Quantity.
	 */
	public function get_qty(): int {
		return $this->qty;
	}

	/**
	 * Line amount excluding tax.
	 */
	public function get_refund_total(): string {
		return $this->refund_total;
	}

	/**
	 * Tax per tax rate ID.
	 *
	 * @return array<int, string>
	 */
	public function get_refund_tax(): array {
		return $this->refund_tax;
	}

	/**
	 * Whether the quantity goes back into stock.
	 */
	public function get_restock(): bool {
		return $this->restock;
	}

	/**
	 * Line amount plus all its taxes.
	 */
	public function get_gross(): float {
		return (float) $this->refund_total + array_sum( array_map( 'floatval', $this->refund_tax ) );
	}
}
