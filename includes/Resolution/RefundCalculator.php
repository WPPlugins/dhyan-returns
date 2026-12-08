<?php
/**
 * Refund amounts for returned quantities (pure maths).
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Resolution;

use DhyanSoftware\Returns\Requests\ActionError;

defined( 'ABSPATH' ) || exit;

/**
 * Proportional line amounts and the checks on a merchant-confirmed refund
 * (planning doc 09 §5): for a returned quantity, the line amount and each tax
 * rate's amount are the order line's amounts ÷ ordered quantity × quantity,
 * capped at what is not refunded yet for that line and never below 0. No tax is
 * ever computed beyond these proportional amounts — WooCommerce stays
 * authoritative for the refund itself.
 *
 * Plain PHP (no WordPress calls). The rounding function is injected:
 * RefundService passes `wc_format_decimal( $x, wc_get_price_decimals() )`.
 */
final class RefundCalculator {

	/**
	 * Tolerance when comparing two rounded amounts.
	 */
	private const EPSILON = 0.0000001;

	/**
	 * Rounds an amount to the store's price decimals and returns a decimal string.
	 *
	 * @var callable(float): string
	 */
	private $round;

	/**
	 * Price decimals (for rounding down to a limit).
	 *
	 * @var int
	 */
	private int $decimals;

	/**
	 * Constructor.
	 *
	 * @param callable(float): string|null $round    Rounding function (default: half up to $decimals).
	 * @param int                          $decimals Price decimals (the default rounding and the cap after rounding).
	 */
	public function __construct( ?callable $round = null, int $decimals = 2 ) {
		$decimals       = max( 0, min( 8, $decimals ) );
		$this->decimals = $decimals;
		$this->round    = $round ?? static function ( float $amount ) use ( $decimals ): string {
			return number_format( round( $amount, $decimals ), $decimals, '.', '' );
		};
	}

	/**
	 * Round an amount and return a non-negative decimal string.
	 *
	 * @param float $amount Amount.
	 */
	public function round( float $amount ): string {
		$rounded = (string) ( $this->round )( max( 0.0, $amount ) );

		return RefundLine::is_amount( $rounded ) ? $rounded : '0';
	}

	/**
	 * The proposed line for one request item.
	 *
	 * Figures (all from the WooCommerce order):
	 * - order_item_id, ordered_qty, requested_qty, refunded_qty (positive), restock;
	 * - line_total (excluding tax) and line_taxes (tax rate ID => amount);
	 * - refunded_total (positive) and refunded_taxes (tax rate ID => positive amount).
	 *
	 * @param array{order_item_id: int, ordered_qty: int, requested_qty: int, refunded_qty: int, line_total: float, line_taxes: array<int, float>, refunded_total: float, refunded_taxes: array<int, float>, restock: bool} $figures Figures.
	 */
	public function line( array $figures ): RefundLine {
		$ordered   = max( 0, (int) $figures['ordered_qty'] );
		$remaining = max( 0, $ordered - max( 0, (int) $figures['refunded_qty'] ) );
		$qty       = max( 0, min( (int) $figures['requested_qty'], $remaining ) );

		$total = $this->share( (float) $figures['line_total'], (float) $figures['refunded_total'], $ordered, $qty );

		$taxes = array();
		foreach ( $figures['line_taxes'] as $rate_id => $tax ) {
			$rate_id = (int) $rate_id;
			if ( $rate_id < 1 ) {
				continue;
			}
			$taxes[ $rate_id ] = $this->share( (float) $tax, (float) ( $figures['refunded_taxes'][ $rate_id ] ?? 0.0 ), $ordered, $qty );
		}

		return new RefundLine( (int) $figures['order_item_id'], $qty, $total, $taxes, (bool) $figures['restock'] );
	}

	/**
	 * Check a merchant-confirmed refund against the fresh proposal.
	 *
	 * Every confirmed line must be a line of the proposal, with 0 < qty ≤ the
	 * proposed qty, 0 ≤ amount ≤ the proposed amount and, per tax rate of the
	 * proposal only, 0 ≤ tax ≤ the proposed tax; the shipping amount must be
	 * 0 ≤ x ≤ the shipping not refunded yet; at least one line.
	 *
	 * @param RefundProposal $proposal  Fresh proposal (the limits).
	 * @param RefundProposal $confirmed What the merchant confirmed.
	 * @param string         $shipping  Shipping excluding tax to refund.
	 * @return array<int, array{code: string, item_id: int}> Errors (empty = valid).
	 */
	public function validate( RefundProposal $proposal, RefundProposal $confirmed, string $shipping ): array {
		$errors = array();

		if ( $confirmed->get_request_id() !== $proposal->get_request_id() || $confirmed->get_order_id() !== $proposal->get_order_id() ) {
			return array( self::error( ActionError::LINE_INVALID ) );
		}

		if ( array() === $confirmed->get_lines() ) {
			$errors[] = self::error( ActionError::NO_LINES );
		}

		foreach ( $confirmed->get_lines() as $item_id => $line ) {
			$limit = $proposal->get_line( $item_id );
			if ( null === $limit ) {
				$errors[] = self::error( ActionError::LINE_INVALID, $item_id );
				continue;
			}
			if ( $line->get_qty() < 1 || $line->get_qty() > $limit->get_qty() ) {
				$errors[] = self::error( ActionError::QTY_INVALID, $item_id );
			}
			if ( ! self::not_above( $line->get_refund_total(), $limit->get_refund_total() ) ) {
				$errors[] = self::error( ActionError::AMOUNT_INVALID, $item_id );
			}

			$limit_taxes = $limit->get_refund_tax();
			foreach ( $line->get_refund_tax() as $rate_id => $tax ) {
				if ( ! array_key_exists( $rate_id, $limit_taxes ) || ! self::not_above( $tax, $limit_taxes[ $rate_id ] ) ) {
					$errors[] = self::error( ActionError::TAX_INVALID, $item_id );
					break;
				}
			}
		}

		if ( ! RefundLine::is_amount( $shipping ) || ! self::not_above( $shipping, $proposal->get_shipping_available() ) ) {
			$errors[] = self::error( ActionError::SHIPPING_INVALID );
		}

		return $errors;
	}

	/**
	 * Check the refund total: more than 0 and at most what WooCommerce still allows.
	 *
	 * @param float $total     Total of the refund (lines, taxes, shipping and its tax).
	 * @param float $remaining $order->get_remaining_refund_amount().
	 * @return array<int, array{code: string, item_id: int}>
	 */
	public static function validate_total( float $total, float $remaining ): array {
		if ( $total <= self::EPSILON || $total > $remaining + self::EPSILON ) {
			return array( self::error( ActionError::TOTAL_INVALID ) );
		}

		return array();
	}

	/**
	 * Proportional shipping tax for refunding part of the shipping lines.
	 *
	 * @param float             $shipping       Shipping excluding tax to refund.
	 * @param float             $shipping_total Shipping excluding tax not refunded yet.
	 * @param array<int, float> $taxes          Shipping tax not refunded yet, per tax rate ID.
	 * @return array<int, string>
	 */
	public function shipping_taxes( float $shipping, float $shipping_total, array $taxes ): array {
		$result = array();
		foreach ( $taxes as $rate_id => $tax ) {
			if ( (int) $rate_id < 1 ) {
				continue;
			}
			$share                    = $shipping_total > self::EPSILON ? (float) $tax * min( 1.0, $shipping / $shipping_total ) : 0.0;
			$result[ (int) $rate_id ] = $this->round_within( $share, max( 0.0, (float) $tax ) );
		}

		return $result;
	}

	/**
	 * Proportional share of an amount, capped at the part not refunded yet.
	 *
	 * @param float $amount   Line amount (or one tax rate's amount).
	 * @param float $refunded Already refunded of it (positive).
	 * @param int   $ordered  Ordered quantity.
	 * @param int   $qty      Quantity to refund.
	 */
	private function share( float $amount, float $refunded, int $ordered, int $qty ): string {
		if ( $ordered < 1 || $qty < 1 ) {
			return $this->round( 0.0 );
		}

		$proportional = $amount / $ordered * $qty;
		$left         = max( 0.0, $amount - abs( $refunded ) );

		return $this->round_within( min( $proportional, $left ), $left );
	}

	/**
	 * Round an amount, but never above a limit: WooCommerce stores line and
	 * tax amounts with more decimals than the price (for example 0.335), and
	 * rounding half up would offer 0.34 of a 0.335 that is left. Above the
	 * limit, the limit rounded down to the price decimals is used (M13-lite).
	 *
	 * @param float $amount Amount (already capped at the limit).
	 * @param float $limit  What is not refunded yet.
	 */
	private function round_within( float $amount, float $limit ): string {
		$rounded = $this->round( $amount );
		if ( (float) $rounded <= $limit + self::EPSILON ) {
			return $rounded;
		}

		$factor = 10 ** $this->decimals;

		// The small addend keeps an amount such as 0.29999999 (float noise for 0.3) at 0.30.
		return $this->round( floor( $limit * $factor + 0.000001 ) / $factor );
	}

	/**
	 * Whether a decimal string is a valid amount not above a limit.
	 *
	 * @param string $amount Amount.
	 * @param string $limit  Limit.
	 */
	private static function not_above( string $amount, string $limit ): bool {
		return RefundLine::is_amount( $amount ) && (float) $amount <= (float) $limit + self::EPSILON;
	}

	/**
	 * An error entry.
	 *
	 * @param string $code    Code.
	 * @param int    $item_id Order item ID.
	 * @return array{code: string, item_id: int}
	 */
	private static function error( string $code, int $item_id = 0 ): array {
		return array(
			'code'    => $code,
			'item_id' => $item_id,
		);
	}
}
