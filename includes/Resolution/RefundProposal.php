<?php
/**
 * Proposed (or merchant-confirmed) refund for a return request.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Resolution;

use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * One RefundLine per request item, keyed by WooCommerce order item ID, plus
 * the shipping amount (excluding tax) still refundable on the order.
 *
 * `RefundService::propose()` builds it from the WooCommerce order; the
 * merchant's screen (M8) sends back a confirmed copy, which
 * `RefundService::refund()` validates against a fresh proposal. Money is never
 * stored from it: the refund itself is a WooCommerce `WC_Order_Refund`.
 *
 * Plain PHP (no WordPress calls), immutable.
 *
 * @api Stable within extension API 1 (returned by Api\Api since 1.1.0).
 */
final class RefundProposal {

	/**
	 * Request row ID.
	 *
	 * @var int
	 */
	private int $request_id;

	/**
	 * WooCommerce order ID.
	 *
	 * @var int
	 */
	private int $order_id;

	/**
	 * Order currency.
	 *
	 * @var string
	 */
	private string $currency;

	/**
	 * Lines keyed by order item ID.
	 *
	 * @var array<int, RefundLine>
	 */
	private array $lines;

	/**
	 * Shipping amount excluding tax not refunded yet (the most a refund may include).
	 *
	 * @var string
	 */
	private string $shipping_available;

	/**
	 * Constructor.
	 *
	 * @param int                 $request_id         Request row ID.
	 * @param int                 $order_id           WooCommerce order ID.
	 * @param string              $currency           Order currency.
	 * @param array<mixed, mixed> $lines              RefundLine objects, one per order item (checked here: a filter may supply them).
	 * @param string              $shipping_available Shipping excluding tax not refunded yet.
	 * @throws InvalidArgumentException When a value is invalid or an order item appears twice.
	 */
	public function __construct( int $request_id, int $order_id, string $currency, array $lines, string $shipping_available = '0' ) {
		if ( $request_id < 1 || $order_id < 1 ) {
			throw new InvalidArgumentException( 'IDs must be positive.' );
		}
		if ( ! RefundLine::is_amount( $shipping_available ) ) {
			throw new InvalidArgumentException( 'Invalid shipping amount.' );
		}

		$keyed = array();
		foreach ( $lines as $line ) {
			if ( ! $line instanceof RefundLine ) {
				throw new InvalidArgumentException( 'Lines must be RefundLine objects.' );
			}
			if ( isset( $keyed[ $line->get_order_item_id() ] ) ) {
				throw new InvalidArgumentException( 'An order item appears twice.' );
			}
			$keyed[ $line->get_order_item_id() ] = $line;
		}

		$this->request_id         = $request_id;
		$this->order_id           = $order_id;
		$this->currency           = $currency;
		$this->lines              = $keyed;
		$this->shipping_available = $shipping_available;
	}

	/**
	 * Request row ID.
	 */
	public function get_request_id(): int {
		return $this->request_id;
	}

	/**
	 * WooCommerce order ID.
	 */
	public function get_order_id(): int {
		return $this->order_id;
	}

	/**
	 * Order currency.
	 */
	public function get_currency(): string {
		return $this->currency;
	}

	/**
	 * Lines keyed by order item ID.
	 *
	 * @return array<int, RefundLine>
	 */
	public function get_lines(): array {
		return $this->lines;
	}

	/**
	 * The line of an order item, if any.
	 *
	 * @param int $order_item_id WooCommerce order item ID.
	 */
	public function get_line( int $order_item_id ): ?RefundLine {
		return $this->lines[ $order_item_id ] ?? null;
	}

	/**
	 * Shipping excluding tax not refunded yet.
	 */
	public function get_shipping_available(): string {
		return $this->shipping_available;
	}

	/**
	 * Sum of the lines including tax (shipping not included).
	 */
	public function get_lines_total(): float {
		$total = 0.0;
		foreach ( $this->lines as $line ) {
			$total += $line->get_gross();
		}

		return $total;
	}

	/**
	 * A copy with other lines (for example the lines a merchant confirmed).
	 *
	 * @param RefundLine[] $lines Lines.
	 * @throws InvalidArgumentException When a line is invalid.
	 */
	public function with_lines( array $lines ): self {
		return new self( $this->request_id, $this->order_id, $this->currency, $lines, $this->shipping_available );
	}
}
