<?php
/**
 * Refunds of return requests through WooCommerce.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Resolution;

use DhyanSoftware\Returns\Access\Capability;
use DhyanSoftware\Returns\Access\SecretProvider;
use DhyanSoftware\Returns\Access\SiteSecret;
use DhyanSoftware\Returns\Domain\Actor;
use DhyanSoftware\Returns\Domain\RequestEvent;
use DhyanSoftware\Returns\Domain\Resolution;
use DhyanSoftware\Returns\Domain\ReturnRequest;
use DhyanSoftware\Returns\Persistence\EventRepository;
use DhyanSoftware\Returns\Persistence\ItemRepository;
use DhyanSoftware\Returns\Persistence\OrderLock;
use DhyanSoftware\Returns\Persistence\RequestRepository;
use DhyanSoftware\Returns\Requests\ActionError;
use DhyanSoftware\Returns\Requests\AuthorizationException;
use DhyanSoftware\Returns\Requests\RequestService;
use DhyanSoftware\Returns\Requests\TransitionRules;
use DhyanSoftware\Returns\Requests\ValidationException;

defined( 'ABSPATH' ) || exit;

/**
 * Proposes and creates the WooCommerce refund that settles a request whose
 * resolution is `refund` (planning doc 09 §5, security strategy 10 §1).
 *
 * Money moves only here, only through `wc_create_refund()`, only for a user
 * with the shop-management capability, and only while the request is
 * approved or received. Each refund carries a fixed marker with the request
 * number in its reason, so a retry or a double click finds the refund it
 * created before and never refunds twice, even when the first attempt stopped
 * between WooCommerce's refund and our event.
 */
final class RefundService {

	/**
	 * Request transitions (complete()).
	 *
	 * @var RequestService
	 */
	private RequestService $service;

	/**
	 * Request storage.
	 *
	 * @var RequestRepository
	 */
	private RequestRepository $requests;

	/**
	 * Item storage.
	 *
	 * @var ItemRepository
	 */
	private ItemRepository $items;

	/**
	 * Event storage.
	 *
	 * @var EventRepository
	 */
	private EventRepository $events;

	/**
	 * Per-order lock.
	 *
	 * @var OrderLock
	 */
	private OrderLock $lock;

	/**
	 * Per-site secret (to find a store credit coupon of the request by its code).
	 *
	 * @var SecretProvider
	 */
	private SecretProvider $secret;

	/**
	 * Constructor.
	 *
	 * @param RequestService|null    $service  Request transitions.
	 * @param RequestRepository|null $requests Request storage.
	 * @param ItemRepository|null    $items    Item storage.
	 * @param EventRepository|null   $events   Event storage.
	 * @param OrderLock|null         $lock     Per-order lock.
	 * @param SecretProvider|null    $secret   Per-site secret.
	 */
	public function __construct(
		?RequestService $service = null,
		?RequestRepository $requests = null,
		?ItemRepository $items = null,
		?EventRepository $events = null,
		?OrderLock $lock = null,
		?SecretProvider $secret = null
	) {
		$this->requests = $requests ?? new RequestRepository();
		$this->items    = $items ?? new ItemRepository();
		$this->events   = $events ?? new EventRepository();
		$this->lock     = $lock ?? new OrderLock();
		$this->secret   = $secret ?? new SiteSecret();
		$this->service  = $service ?? new RequestService( null, null, $this->requests, $this->items, $this->events, null, $this->lock );
	}

	/**
	 * The marker in the reason of a request's refund (request number, no personal data).
	 *
	 * @param ReturnRequest $request Request.
	 */
	public static function marker( ReturnRequest $request ): string {
		return '[dhyan-returns ' . $request->get_number() . ']';
	}

	/**
	 * The proposed refund: one line per request item, shipping 0 (shown to the
	 * merchant to edit before confirming). Filtered by
	 * `dhyan_returns_refund_proposal`; a filtered value that is not a
	 * RefundProposal of the same request and order is ignored.
	 *
	 * @param ReturnRequest $request Request.
	 * @throws ValidationException When the order no longer exists (`order_missing`).
	 */
	public function propose( ReturnRequest $request ): RefundProposal {
		$proposal = $this->maximum( $request );

		/**
		 * Filters the refund proposed to the merchant for a return request.
		 *
		 * The merchant's confirmed refund is always checked against the
		 * unfiltered maximum (what WooCommerce lets the request refund), so a
		 * filter can change what is suggested, not the limits.
		 *
		 * @since 1.0.0
		 *
		 * @param RefundProposal $proposal   Proposal.
		 * @param int            $request_id Request ID.
		 */
		return self::proposal_or( apply_filters( 'dhyan_returns_refund_proposal', $proposal, $request->get_id() ), $proposal );
	}

	/**
	 * The filtered proposal when it is a RefundProposal of the same request and order, otherwise the original.
	 *
	 * @param mixed          $filtered Filtered value (any type: filters may return anything).
	 * @param RefundProposal $original Original proposal.
	 */
	private static function proposal_or( $filtered, RefundProposal $original ): RefundProposal {
		if ( $filtered instanceof RefundProposal && $filtered->get_request_id() === $original->get_request_id() && $filtered->get_order_id() === $original->get_order_id() ) {
			return $filtered;
		}

		return $original;
	}

	/**
	 * The most the request may refund, from the WooCommerce order (unfiltered):
	 * the limits for a confirmed refund and for a store credit.
	 *
	 * @param ReturnRequest $request Request.
	 * @throws ValidationException When the order no longer exists (`order_missing`).
	 */
	public function maximum( ReturnRequest $request ): RefundProposal {
		$order = wc_get_order( $request->get_order_id() );
		if ( ! $order instanceof \WC_Order ) {
			$invalid = new ValidationException( ActionError::errors( ActionError::ORDER_MISSING ) );
			throw $invalid;
		}

		return $this->compute( $request, $order );
	}

	/**
	 * Create the refund for a request and complete it.
	 *
	 * `$confirmed` is the proposal as the merchant confirmed it (they may lower
	 * quantities and amounts, drop lines and choose restocking per line). It is
	 * checked line by line against a fresh, unfiltered proposal under the
	 * order lock. `$refund_payment` asks the order's payment gateway to refund
	 * the money; when it is false, or the gateway does not support refunds,
	 * WooCommerce records a manual refund and the merchant pays the customer
	 * outside WooCommerce. When WooCommerce refunded but our event could not
	 * be stored, a RuntimeException is thrown; retrying records the event and
	 * refunds nothing.
	 *
	 * @param int            $request_id     Request ID.
	 * @param RefundProposal $confirmed      Confirmed lines.
	 * @param bool           $refund_payment Refund through the payment gateway when it supports refunds.
	 * @param string         $shipping       Shipping excluding tax to refund (decimal string, default 0).
	 * @throws AuthorizationException When the current user may not manage returns.
	 * @throws ValidationException When a rule is broken or the order is busy; nothing was refunded.
	 */
	public function refund( int $request_id, RefundProposal $confirmed, bool $refund_payment, string $shipping = '0' ): RefundOutcome {
		if ( ! Capability::current_user_can_manage() ) {
			$denied = new AuthorizationException();
			throw $denied;
		}

		$request = $this->requests->find_by_id( $request_id );
		if ( null === $request ) {
			$invalid = new ValidationException( ActionError::errors( ActionError::NOT_FOUND ) );
			throw $invalid;
		}

		$order_id = $request->get_order_id();
		if ( ! $this->lock->acquire( $order_id ) ) {
			$invalid = new ValidationException( ActionError::errors( ActionError::BUSY ) );
			throw $invalid;
		}

		try {
			return $this->refund_locked( $request_id, $confirmed, $refund_payment, $shipping );
		} finally {
			$this->lock->release( $order_id );
		}
	}

	/**
	 * The refund, under the order lock.
	 *
	 * @param int            $request_id     Request ID.
	 * @param RefundProposal $confirmed      Confirmed lines.
	 * @param bool           $refund_payment Gateway refund wanted.
	 * @param string         $shipping       Shipping excluding tax.
	 * @throws ValidationException When a rule is broken.
	 */
	private function refund_locked( int $request_id, RefundProposal $confirmed, bool $refund_payment, string $shipping ): RefundOutcome {
		$request = $this->requests->find_by_id_fresh( $request_id );
		$order   = null !== $request ? wc_get_order( $request->get_order_id() ) : false;
		if ( null === $request ) {
			$invalid = new ValidationException( ActionError::errors( ActionError::NOT_FOUND ) );
			throw $invalid;
		}
		if ( ! $order instanceof \WC_Order ) {
			$invalid = new ValidationException( ActionError::errors( ActionError::ORDER_MISSING ) );
			throw $invalid;
		}

		// Idempotency first: a refund of this request that exists already is never repeated.
		$existing = $this->find_existing( $request, $order );
		if ( null !== $existing ) {
			if ( ! $existing['recorded'] ) {
				$this->record( $request, $existing['refund_id'], $existing['amount'], $existing['gateway'], $existing['lines'] );
			}
			$this->complete_if_open( $request );

			return RefundOutcome::existing( $existing['refund_id'], $existing['amount'], $existing['gateway'] );
		}

		$settled = $this->has_credit( $request );
		$codes   = TransitionRules::check_settlement( $request->get_status(), $request->get_resolution(), Resolution::REFUND, $settled );
		if ( array() !== $codes ) {
			$invalid = new ValidationException( ActionError::errors( $codes[0] ) );
			throw $invalid;
		}

		$calculator = self::calculator();
		$maximum    = $this->compute( $request, $order );
		$errors     = $calculator->validate( $maximum, $confirmed, $shipping );
		if ( array() !== $errors ) {
			$invalid = new ValidationException( $errors );
			throw $invalid;
		}

		$line_items = array();
		$total      = 0.0;
		$restock    = array();
		$lines      = array();
		foreach ( $confirmed->get_lines() as $item_id => $line ) {
			$taxes = array();
			foreach ( $line->get_refund_tax() as $rate_id => $tax ) {
				$taxes[ $rate_id ] = $calculator->round( (float) $tax );
				$total            += (float) $taxes[ $rate_id ];
			}
			$amount                 = $calculator->round( (float) $line->get_refund_total() );
			$total                 += (float) $amount;
			$line_items[ $item_id ] = array(
				'qty'          => $line->get_qty(),
				'refund_total' => $amount,
				'refund_tax'   => $taxes,
			);
			$lines[ $item_id ]      = $line->get_qty();
			if ( $line->get_restock() ) {
				$restock[ $item_id ] = array( 'qty' => $line->get_qty() );
			}
		}

		foreach ( $this->shipping_lines( $order, (float) $shipping, $calculator ) as $item_id => $shipping_line ) {
			$line_items[ $item_id ] = $shipping_line;
			$total                 += (float) $shipping_line['refund_total'] + array_sum( array_map( 'floatval', $shipping_line['refund_tax'] ) );
		}

		$amount = $calculator->round( $total );
		$errors = RefundCalculator::validate_total( (float) $amount, (float) $order->get_remaining_refund_amount() );
		if ( array() !== $errors ) {
			$invalid = new ValidationException( $errors );
			throw $invalid;
		}

		$gateway     = $refund_payment && self::gateway_supports_refunds( $order );
		$restock_all = array() !== $restock && count( $restock ) === count( $lines );

		$refund = wc_create_refund(
			array(
				'order_id'       => $order->get_id(),
				'amount'         => $amount,
				'reason'         => sprintf(
					/* translators: %s: return request number, for example R-000123. */
					__( 'Refund for return request %s', 'dhyan-returns' ),
					$request->get_number()
				) . ' ' . self::marker( $request ),
				'line_items'     => $line_items,
				'refund_payment' => $gateway,
				'restock_items'  => $restock_all,
			)
		);

		if ( is_wp_error( $refund ) ) {
			// The code only: the message may repeat what the gateway answered.
			self::log( 'A refund for a return request was refused by WooCommerce (error code: ' . sanitize_key( (string) $refund->get_error_code() ) . '). Nothing was recorded.' );

			return RefundOutcome::failed();
		}

		if ( ! $restock_all && array() !== $restock ) {
			// Some lines restock and some do not: WooCommerce's flag covers all lines, so restock the chosen ones only.
			$fresh = wc_get_order( $order->get_id() );
			if ( $fresh instanceof \WC_Order ) {
				wc_restock_refunded_items( $fresh, $restock );
			}
		}

		$this->record( $request, (int) $refund->get_id(), $amount, $gateway, $lines );
		$this->complete_if_open( $request );

		return RefundOutcome::created( (int) $refund->get_id(), $amount, $gateway );
	}

	/**
	 * Record the refund event, the order note and the action.
	 *
	 * @param ReturnRequest   $request   Request.
	 * @param int             $refund_id WooCommerce refund ID.
	 * @param string          $amount    Amount.
	 * @param bool            $gateway   Gateway refund.
	 * @param array<int, int> $lines     Order item ID => quantity.
	 * @throws \RuntimeException When the event cannot be stored.
	 */
	private function record( ReturnRequest $request, int $refund_id, string $amount, bool $gateway, array $lines ): void {
		try {
			$this->events->append(
				RequestEvent::create(
					$request->get_id(),
					RequestEvent::TYPE_REFUND,
					RequestEvent::VISIBILITY_PRIVATE,
					Actor::MERCHANT,
					get_current_user_id(),
					'',
					array(
						'refund_id' => $refund_id,
						'amount'    => $amount,
						'currency'  => $request->get_currency(),
						'gateway'   => $gateway,
						'lines'     => $lines,
					)
				)
			);
		} catch ( \RuntimeException $e ) {
			self::log( 'A refund for a return request was created in WooCommerce, but its event could not be stored. Retrying the refund records it without refunding again.' );
			$failure = new \RuntimeException( 'The refund event could not be stored.', 0, $e );
			throw $failure;
		}

		$order = wc_get_order( $request->get_order_id() );
		if ( $order instanceof \WC_Order ) {
			$order->add_order_note(
				$gateway
					? sprintf(
						/* translators: 1: return request number, 2: WooCommerce refund ID. */
						__( 'Return request %1$s: refund #%2$d created and sent to the payment gateway.', 'dhyan-returns' ),
						$request->get_number(),
						$refund_id
					)
					: sprintf(
						/* translators: 1: return request number, 2: WooCommerce refund ID. */
						__( 'Return request %1$s: manual refund #%2$d recorded. Pay the customer outside WooCommerce.', 'dhyan-returns' ),
						$request->get_number(),
						$refund_id
					)
			);
		}

		/**
		 * Fires after the WooCommerce refund of a return request is recorded.
		 *
		 * @since 1.0.0
		 *
		 * @param int $request_id Request ID.
		 * @param int $refund_id  WooCommerce refund ID.
		 */
		do_action( 'dhyan_returns_refund_created', $request->get_id(), $refund_id );
	}

	/**
	 * Complete the request when it is still approved or received.
	 *
	 * @param ReturnRequest $request Request (status as read under the lock).
	 * @throws ValidationException When the transition is refused.
	 */
	private function complete_if_open( ReturnRequest $request ): void {
		if ( in_array( $request->get_status(), TransitionRules::SETTLEABLE, true ) ) {
			$this->service->complete( $request->get_id() );
		}
	}

	/**
	 * Whether a refund of this request exists: its event, or a WooCommerce
	 * refund with its marker whose event is missing (a crash after
	 * `wc_create_refund()`). StoreCreditService checks this under the order
	 * lock, so a request is never refunded and credited.
	 *
	 * @param ReturnRequest $request Request.
	 * @param \WC_Order     $order   Order.
	 */
	public function has_refund( ReturnRequest $request, \WC_Order $order ): bool {
		return null !== $this->find_existing( $request, $order );
	}

	/**
	 * Whether a store credit of this request exists: its event, or a coupon
	 * with the request's code whose event is missing (a crash after the
	 * coupon was saved).
	 *
	 * @param ReturnRequest $request Request.
	 */
	private function has_credit( ReturnRequest $request ): bool {
		if ( array() !== $this->events->find_by_request_and_type( $request->get_id(), RequestEvent::TYPE_CREDIT ) ) {
			return true;
		}

		return StoreCreditService::find_coupon_id( CouponCode::for_request( $request->get_public_id(), $this->secret->get() ) ) > 0;
	}

	/**
	 * The refund of this request recorded before (event) or created before
	 * (a WooCommerce refund whose reason has the marker).
	 *
	 * @param ReturnRequest $request Request.
	 * @param \WC_Order     $order   Order.
	 * @return array{refund_id: int, amount: string, gateway: bool, lines: array<int, int>, recorded: bool}|null
	 */
	private function find_existing( ReturnRequest $request, \WC_Order $order ): ?array {
		foreach ( $this->events->find_by_request_and_type( $request->get_id(), RequestEvent::TYPE_REFUND ) as $event ) {
			$data = $event->get_data();

			return array(
				'refund_id' => (int) ( $data['refund_id'] ?? 0 ),
				'amount'    => is_string( $data['amount'] ?? null ) ? $data['amount'] : '0',
				'gateway'   => true === ( $data['gateway'] ?? false ),
				'lines'     => array(),
				'recorded'  => true,
			);
		}

		$marker = self::marker( $request );
		$fresh  = wc_get_order( $order->get_id() );
		foreach ( $fresh instanceof \WC_Order ? $fresh->get_refunds() : array() as $refund ) {
			if ( ! $refund instanceof \WC_Order_Refund || false === strpos( (string) $refund->get_reason(), $marker ) ) {
				continue;
			}

			$lines = array();
			foreach ( $refund->get_items( 'line_item' ) as $refunded_item ) {
				$item_id = absint( $refunded_item->get_meta( '_refunded_item_id' ) );
				if ( $item_id > 0 && $refunded_item instanceof \WC_Order_Item_Product ) {
					$lines[ $item_id ] = ( $lines[ $item_id ] ?? 0 ) + abs( (int) $refunded_item->get_quantity() );
				}
			}

			return array(
				'refund_id' => (int) $refund->get_id(),
				'amount'    => (string) $refund->get_amount(),
				'gateway'   => (bool) $refund->get_refunded_payment(),
				'lines'     => $lines,
				'recorded'  => false,
			);
		}

		return null;
	}

	/**
	 * The unfiltered proposal from the order.
	 *
	 * @param ReturnRequest $request Request.
	 * @param \WC_Order     $order   Order.
	 */
	private function compute( ReturnRequest $request, \WC_Order $order ): RefundProposal {
		$calculator = self::calculator();

		$requested = array();
		$restock   = array();
		foreach ( $this->items->find_by_request( $request->get_id() ) as $item ) {
			$item_id               = $item->get_order_item_id();
			$requested[ $item_id ] = ( $requested[ $item_id ] ?? 0 ) + $item->get_qty();
			$restock[ $item_id ]   = ( $restock[ $item_id ] ?? false ) || $item->get_restock();
		}

		$lines = array();
		foreach ( $requested as $item_id => $qty ) {
			$order_item = $order->get_item( $item_id );
			if ( ! $order_item instanceof \WC_Order_Item_Product ) {
				continue;
			}

			$line_taxes     = array();
			$refunded_taxes = array();
			$taxes          = $order_item->get_taxes();
			foreach ( is_array( $taxes['total'] ?? null ) ? $taxes['total'] : array() as $rate_id => $tax ) {
				$rate_id = (int) $rate_id;
				if ( $rate_id < 1 || ! is_numeric( $tax ) ) {
					continue;
				}
				$line_taxes[ $rate_id ]     = (float) $tax;
				$refunded_taxes[ $rate_id ] = abs( (float) $order->get_tax_refunded_for_item( $item_id, $rate_id ) );
			}

			$lines[] = $calculator->line(
				array(
					'order_item_id'  => $item_id,
					'ordered_qty'    => (int) $order_item->get_quantity(),
					'requested_qty'  => $qty,
					// WooCommerce reports refunded quantities as negative numbers.
					'refunded_qty'   => abs( (int) $order->get_qty_refunded_for_item( $item_id ) ),
					'line_total'     => (float) $order_item->get_total(),
					'line_taxes'     => $line_taxes,
					'refunded_total' => abs( (float) $order->get_total_refunded_for_item( $item_id ) ),
					'refunded_taxes' => $refunded_taxes,
					'restock'        => $restock[ $item_id ],
				)
			);
		}

		$shipping = $calculator->round( (float) $order->get_shipping_total() - abs( (float) $order->get_total_shipping_refunded() ) );

		return new RefundProposal( $request->get_id(), (int) $order->get_id(), (string) $order->get_currency(), $lines, $shipping );
	}

	/**
	 * Refund lines for part of the shipping: spread over the shipping lines
	 * in order, each with its tax in proportion.
	 *
	 * @param \WC_Order        $order      Order.
	 * @param float            $shipping   Shipping excluding tax to refund (already validated).
	 * @param RefundCalculator $calculator Calculator.
	 * @return array<int, array{qty: int, refund_total: string, refund_tax: array<int, string>}>
	 */
	private function shipping_lines( \WC_Order $order, float $shipping, RefundCalculator $calculator ): array {
		$lines = array();
		$left  = $shipping;

		foreach ( $order->get_items( 'shipping' ) as $item_id => $item ) {
			if ( $left <= 0.0 || ! $item instanceof \WC_Order_Item_Shipping ) {
				continue;
			}

			$item_id   = (int) $item_id;
			$available = max( 0.0, (float) $item->get_total() - abs( (float) $order->get_total_refunded_for_item( $item_id, 'shipping' ) ) );
			if ( $available <= 0.0 ) {
				continue;
			}

			$take  = min( $left, $available );
			$left -= $take;

			$taxes_left = array();
			$taxes      = $item->get_taxes();
			foreach ( is_array( $taxes['total'] ?? null ) ? $taxes['total'] : array() as $rate_id => $tax ) {
				if ( (int) $rate_id > 0 && is_numeric( $tax ) ) {
					$taxes_left[ (int) $rate_id ] = max( 0.0, (float) $tax - abs( (float) $order->get_tax_refunded_for_item( $item_id, (int) $rate_id, 'shipping' ) ) );
				}
			}

			$lines[ $item_id ] = array(
				'qty'          => 0,
				'refund_total' => $calculator->round( $take ),
				'refund_tax'   => $calculator->shipping_taxes( $take, $available, $taxes_left ),
			);
		}

		return $lines;
	}

	/**
	 * Whether the order's payment gateway can refund this order through its
	 * API: the gateway exists, supports `refunds` and its
	 * `can_refund_order()` agrees (a gateway may support refunds in general
	 * but not for one order, for example without a transaction ID). Used by
	 * refund() and by the admin screen, so the screen never offers a gateway
	 * refund the service would not make.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function gateway_supports_refunds( \WC_Order $order ): bool {
		return null !== self::refund_gateway( $order );
	}

	/**
	 * The order's payment gateway when it can refund this order, else null.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function refund_gateway( \WC_Order $order ): ?\WC_Payment_Gateway {
		$method = (string) $order->get_payment_method();
		if ( '' === $method || ! function_exists( 'WC' ) ) {
			return null;
		}

		$gateways = WC()->payment_gateways()->payment_gateways();
		$gateway  = $gateways[ $method ] ?? null;

		if ( ! $gateway instanceof \WC_Payment_Gateway || ! $gateway->supports( 'refunds' ) ) {
			return null;
		}

		return (bool) $gateway->can_refund_order( $order ) ? $gateway : null;
	}

	/**
	 * The calculator with WooCommerce's rounding.
	 */
	private static function calculator(): RefundCalculator {
		$decimals = (int) wc_get_price_decimals();

		return new RefundCalculator(
			static function ( float $amount ) use ( $decimals ): string {
				return (string) wc_format_decimal( $amount, $decimals );
			},
			$decimals
		);
	}

	/**
	 * Log a fixed message without personal data.
	 *
	 * @param string $message Message.
	 */
	private static function log( string $message ): void {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->warning( $message, array( 'source' => 'dhyan-returns' ) );
		}
	}
}
