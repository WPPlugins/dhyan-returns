<?php
/**
 * Store credit for return requests (WooCommerce coupons).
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
use DhyanSoftware\Returns\Settings\SettingsStore;

defined( 'ABSPATH' ) || exit;

/**
 * Issues one single-use, email-restricted WooCommerce coupon per request
 * whose resolution is `store_credit` (planning doc 09 §5, security strategy
 * 10 §1), then completes the request.
 *
 * The coupon code is derived from the request (Resolution\CouponCode), so a
 * retry finds the coupon it created before. The code never goes to a log, a
 * hook, an event or an order note; only the coupon ID is recorded.
 */
final class StoreCreditService {

	/**
	 * Request transitions (complete()).
	 *
	 * @var RequestService
	 */
	private RequestService $service;

	/**
	 * Refund maths (the amount cap).
	 *
	 * @var RefundService
	 */
	private RefundService $refunds;

	/**
	 * Request storage.
	 *
	 * @var RequestRepository
	 */
	private RequestRepository $requests;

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
	 * Settings.
	 *
	 * @var SettingsStore
	 */
	private SettingsStore $settings;

	/**
	 * Per-site secret.
	 *
	 * @var SecretProvider
	 */
	private SecretProvider $secret;

	/**
	 * Constructor.
	 *
	 * @param RequestService|null    $service  Request transitions.
	 * @param RequestRepository|null $requests Request storage.
	 * @param EventRepository|null   $events   Event storage.
	 * @param OrderLock|null         $lock     Per-order lock.
	 * @param SettingsStore|null     $settings Settings.
	 * @param SecretProvider|null    $secret   Per-site secret.
	 * @param RefundService|null     $refunds  Refund maths.
	 */
	public function __construct(
		?RequestService $service = null,
		?RequestRepository $requests = null,
		?EventRepository $events = null,
		?OrderLock $lock = null,
		?SettingsStore $settings = null,
		?SecretProvider $secret = null,
		?RefundService $refunds = null
	) {
		$items          = new ItemRepository();
		$this->requests = $requests ?? new RequestRepository();
		$this->events   = $events ?? new EventRepository();
		$this->lock     = $lock ?? new OrderLock();
		$this->settings = $settings ?? new SettingsStore();
		$this->secret   = $secret ?? new SiteSecret();
		$this->service  = $service ?? new RequestService( null, $this->settings, $this->requests, $items, $this->events, null, $this->lock );
		$this->refunds  = $refunds ?? new RefundService( $this->service, $this->requests, $items, $this->events, $this->lock, $this->secret );
	}

	/**
	 * Issue the store credit of a request and complete it.
	 *
	 * When the coupon was saved but our event could not be stored, a
	 * RuntimeException is thrown; retrying records the event and issues no
	 * second coupon.
	 *
	 * @param int    $request_id Request ID.
	 * @param string $amount     Credit amount (decimal string, more than 0 and at most the request's refundable value).
	 * @throws AuthorizationException When the current user may not manage returns.
	 * @throws ValidationException When a rule is broken or the order is busy; nothing was issued.
	 */
	public function issue( int $request_id, string $amount ): CreditOutcome {
		if ( ! Capability::current_user_can_manage() ) {
			$denied = new AuthorizationException();
			throw $denied;
		}

		return $this->issue_as( $request_id, $amount, Actor::MERCHANT );
	}

	/**
	 * Issue the store credit of a request and complete it, as the store
	 * itself (`Actor::SYSTEM`, actor ID 0): no capability check. For code that
	 * acts for the store without a merchant (scheduled jobs, rules), reached
	 * through `Api\SystemActions::issue_store_credit()`; never from a request
	 * handler. Every other rule of issue() applies (lock, fresh read, one
	 * credit per request, the amount limit, the completion as system).
	 *
	 * @since 1.1.0
	 *
	 * @param int    $request_id Request ID.
	 * @param string $amount     Credit amount.
	 * @throws ValidationException When a rule is broken or the order is busy; nothing was issued.
	 */
	public function system_issue( int $request_id, string $amount ): CreditOutcome {
		return $this->issue_as( $request_id, $amount, Actor::SYSTEM );
	}

	/**
	 * The one path of issue() and system_issue(): lock, then issue_locked().
	 *
	 * @param int    $request_id Request ID.
	 * @param string $amount     Amount.
	 * @param string $actor      Actor::MERCHANT or Actor::SYSTEM.
	 * @throws ValidationException When a rule is broken or the order is busy.
	 */
	private function issue_as( int $request_id, string $amount, string $actor ): CreditOutcome {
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
			return $this->issue_locked( $request_id, trim( $amount ), $actor );
		} finally {
			$this->lock->release( $order_id );
		}
	}

	/**
	 * The store credit, under the order lock.
	 *
	 * @param int    $request_id Request ID.
	 * @param string $amount     Amount.
	 * @param string $actor      Actor::MERCHANT or Actor::SYSTEM.
	 * @throws ValidationException When a rule is broken.
	 */
	private function issue_locked( int $request_id, string $amount, string $actor ): CreditOutcome {
		$request = $this->requests->find_by_id_fresh( $request_id );
		if ( null === $request ) {
			$invalid = new ValidationException( ActionError::errors( ActionError::NOT_FOUND ) );
			throw $invalid;
		}
		$order = wc_get_order( $request->get_order_id() );
		if ( ! $order instanceof \WC_Order ) {
			$invalid = new ValidationException( ActionError::errors( ActionError::ORDER_MISSING ) );
			throw $invalid;
		}

		$code = CouponCode::for_request( $request->get_public_id(), $this->secret->get() );

		// One credit per request: an event, or a coupon with this request's code, means it was issued before.
		foreach ( $this->events->find_by_request_and_type( $request->get_id(), RequestEvent::TYPE_CREDIT ) as $event ) {
			$data = $event->get_data();
			$this->complete_if_open( $request, $actor );

			$destination = is_string( $data['destination'] ?? null ) ? $data['destination'] : CreditOutcome::DESTINATION_COUPON;

			return CreditOutcome::existing(
				(int) ( $data['coupon_id'] ?? 0 ),
				is_string( $data['amount'] ?? null ) ? $data['amount'] : '0',
				is_string( $data['expires_at'] ?? null ) ? $data['expires_at'] : '',
				$destination,
				CreditOutcome::DESTINATION_COUPON === $destination ? -1 : (int) ( $data['reference_id'] ?? 0 )
			);
		}

		$coupon_id = self::find_coupon_id( $code );
		if ( $coupon_id > 0 ) {
			$coupon  = new \WC_Coupon( $coupon_id );
			$expires = $coupon->get_date_expires();
			$found   = CreditOutcome::existing( $coupon_id, (string) wc_format_decimal( $coupon->get_amount() ), null !== $expires ? gmdate( 'Y-m-d H:i:s', $expires->getTimestamp() ) : '' );
			$this->record( $request, $found, $actor );
			$this->complete_if_open( $request, $actor );

			return $found;
		}

		// A refund event, or a WooCommerce refund with the request's marker whose event is missing.
		$settled = $this->refunds->has_refund( $request, $order );
		$codes   = TransitionRules::check_settlement( $request->get_status(), $request->get_resolution(), Resolution::STORE_CREDIT, $settled );
		if ( array() !== $codes ) {
			$invalid = new ValidationException( ActionError::errors( $codes[0] ) );
			throw $invalid;
		}

		$decimals = (int) wc_get_price_decimals();
		$maximum  = $this->refunds->maximum( $request )->get_lines_total();
		$original = (string) wc_format_decimal( $maximum, $decimals );
		$filtered = self::credit_limit( $original, $request->get_id() );
		// Unfiltered: the exact (unrounded) maximum, as before 1.1.0.
		$limit = $filtered === $original ? $maximum : (float) $filtered;
		if ( ! RefundLine::is_amount( $amount ) || (float) $amount <= 0.0 || (float) $amount > $limit + 0.0000001 ) {
			$invalid = new ValidationException( ActionError::errors( ActionError::CREDIT_AMOUNT_INVALID ) );
			throw $invalid;
		}
		$amount = (string) wc_format_decimal( $amount, $decimals );
		if ( (float) $amount <= 0.0 ) {
			$invalid = new ValidationException( ActionError::errors( ActionError::CREDIT_AMOUNT_INVALID ) );
			throw $invalid;
		}

		$email = (string) $order->get_billing_email();
		if ( '' === trim( $email ) ) {
			$invalid = new ValidationException( ActionError::errors( ActionError::NO_BILLING_EMAIL ) );
			throw $invalid;
		}

		$currency = (string) get_woocommerce_currency();

		/**
		 * Filters whether the store credit of a request is recorded somewhere
		 * else instead of a WooCommerce coupon.
		 *
		 * Runs under the order lock, after every check (one credit per
		 * request, the status, the amount limit, the billing email). Return
		 * null to let the plugin issue its coupon, or
		 * `array{ destination: string, reference_id: int, amount: string }`
		 * after recording the credit: `destination` a lower-case key of 1 to
		 * 40 characters other than `coupon`, `reference_id` 1 or more, and
		 * `amount` exactly the amount passed here. The plugin then records the
		 * credit event (coupon ID 0), adds an order note, fires
		 * `dhyan_returns_credit_recorded` (not `dhyan_returns_credit_issued`),
		 * sends no coupon email and completes the request. Any other value is
		 * ignored and the coupon is issued. A callback must be idempotent per
		 * request: when recording the event fails, a retry calls it again.
		 *
		 * @since 1.1.0
		 *
		 * @param array<string, mixed>|null $issued     Null (no other destination).
		 * @param int                       $request_id Request ID.
		 * @param string                    $amount     Validated credit amount (decimal string).
		 * @param string                    $currency   Currency of the amount (the store currency, as coupons use).
		 */
		$other = CreditOutcome::from_filter( apply_filters( 'dhyan_returns_pre_issue_store_credit', null, $request->get_id(), $amount, $currency ), $amount );
		if ( null !== $other ) {
			$this->record( $request, $other, $actor );
			$this->complete_if_open( $request, $actor );

			return $other;
		}

		$days    = $this->settings->get()->get_store_credit_expiry_days();
		$expires = $days > 0 ? time() + $days * DAY_IN_SECONDS : null;

		try {
			$coupon = new \WC_Coupon();
			$coupon->set_code( $code );
			$coupon->set_discount_type( 'fixed_cart' );
			$coupon->set_amount( (float) $amount );
			$coupon->set_individual_use( false );
			$coupon->set_usage_limit( 1 );
			$coupon->set_usage_limit_per_user( 1 );
			$coupon->set_email_restrictions( array( $email ) );
			$coupon->set_date_expires( $expires );
			$coupon->set_description(
				sprintf(
					/* translators: %s: return request number, for example R-000123. */
					__( 'Store credit for return request %s', 'dhyan-returns' ),
					$request->get_number()
				)
			);
			$coupon_id = (int) $coupon->save();
		} catch ( \Exception $e ) {
			$coupon_id = 0;
		}

		if ( $coupon_id < 1 ) {
			self::log( 'A store credit coupon for a return request could not be saved. Nothing was recorded.' );

			return CreditOutcome::failed();
		}

		$issued = CreditOutcome::issued( $coupon_id, $amount, null !== $expires ? gmdate( 'Y-m-d H:i:s', $expires ) : '' );
		$this->record( $request, $issued, $actor );
		$this->complete_if_open( $request, $actor );

		return $issued;
	}

	/**
	 * The most store credit a request may get (also shown on the merchant's
	 * credit form): the refundable value of its lines, filtered by
	 * `dhyan_returns_store_credit_limit`. A filtered value that is not a
	 * decimal string of 0 or more is ignored.
	 *
	 * @since 1.1.0
	 *
	 * @param string $limit      Refundable value of the request's lines (decimal string, price decimals).
	 * @param int    $request_id Request ID.
	 */
	public static function credit_limit( string $limit, int $request_id ): string {
		/**
		 * Filters the most store credit a request may get.
		 *
		 * The default is the refundable value of the request's lines. The
		 * merchant's credit form shows the filtered value and the issue step
		 * checks against it. Return a decimal string of 0 or more (for example
		 * "25.00"); anything else is ignored.
		 *
		 * @since 1.1.0
		 *
		 * @param string $limit      Limit (decimal string).
		 * @param int    $request_id Request ID.
		 */
		return self::amount_or( apply_filters( 'dhyan_returns_store_credit_limit', $limit, $request_id ), $limit );
	}

	/**
	 * The amount the merchant's credit form suggests: the proposal (at most
	 * the refundable value), filtered by `dhyan_returns_store_credit_suggestion`,
	 * then capped at the limit. A filtered value that is not a decimal string
	 * of 0 or more is ignored.
	 *
	 * @since 1.1.0
	 *
	 * @param string $amount     Suggested amount (decimal string).
	 * @param string $limit      The limit (credit_limit()).
	 * @param int    $request_id Request ID.
	 */
	public static function credit_suggestion( string $amount, string $limit, int $request_id ): string {
		/**
		 * Filters the store credit amount pre-filled on the merchant's credit form.
		 *
		 * The value is capped at the limit (`dhyan_returns_store_credit_limit`)
		 * afterwards. Return a decimal string of 0 or more; anything else is
		 * ignored.
		 *
		 * @since 1.1.0
		 *
		 * @param string $amount     Suggested amount (decimal string).
		 * @param int    $request_id Request ID.
		 */
		$amount = self::amount_or( apply_filters( 'dhyan_returns_store_credit_suggestion', $amount, $request_id ), $amount );

		return (float) $amount > (float) $limit ? $limit : $amount;
	}

	/**
	 * A filtered amount when it is a decimal string of 0 or more, else the original.
	 *
	 * @param mixed  $filtered Filtered value (any type a callback returned).
	 * @param string $original Original amount.
	 */
	public static function amount_or( $filtered, string $original ): string {
		return is_string( $filtered ) && RefundLine::is_amount( $filtered ) ? $filtered : $original;
	}

	/**
	 * Record the credit event, the order note and the actions (never the code).
	 *
	 * @param ReturnRequest $request Request.
	 * @param CreditOutcome $credit  Issued or found coupon, or a credit an extension recorded.
	 * @param string        $actor   Actor::MERCHANT or Actor::SYSTEM (actor ID 0).
	 * @throws \RuntimeException When the event cannot be stored.
	 */
	private function record( ReturnRequest $request, CreditOutcome $credit, string $actor ): void {
		$coupon = CreditOutcome::DESTINATION_COUPON === $credit->get_destination();
		$data   = array(
			'coupon_id'  => $credit->get_coupon_id(),
			'amount'     => $credit->get_amount(),
			'currency'   => (string) get_woocommerce_currency(),
			'expires_at' => '' === $credit->get_expires_at() ? null : $credit->get_expires_at(),
		);
		if ( ! $coupon ) {
			$data = array(
				'coupon_id'    => 0,
				'destination'  => $credit->get_destination(),
				'reference_id' => $credit->get_reference_id(),
				'amount'       => $credit->get_amount(),
				'currency'     => (string) get_woocommerce_currency(),
				'expires_at'   => null,
			);
		}

		try {
			$this->events->append(
				RequestEvent::create(
					$request->get_id(),
					RequestEvent::TYPE_CREDIT,
					RequestEvent::VISIBILITY_PRIVATE,
					$actor,
					Actor::SYSTEM === $actor ? 0 : get_current_user_id(),
					'',
					$data
				)
			);
		} catch ( \RuntimeException $e ) {
			self::log( 'A store credit coupon for a return request was saved, but its event could not be stored. Retrying records it without issuing another coupon.' );
			$failure = new \RuntimeException( 'The store credit event could not be stored.', 0, $e );
			throw $failure;
		}

		$order = wc_get_order( $request->get_order_id() );
		if ( $order instanceof \WC_Order ) {
			$order->add_order_note(
				$coupon
					? sprintf(
						/* translators: 1: return request number, 2: WooCommerce coupon ID. */
						__( 'Return request %1$s: store credit coupon #%2$d issued to the customer.', 'dhyan-returns' ),
						$request->get_number(),
						$credit->get_coupon_id()
					)
					: sprintf(
						/* translators: %s: return request number, for example R-000123. */
						__( 'Return request %s: store credit recorded.', 'dhyan-returns' ),
						$request->get_number()
					)
			);
		}

		if ( $coupon ) {
			/**
			 * Fires after the store credit coupon of a return request is recorded.
			 *
			 * The coupon code is not passed; load the coupon by ID where it must
			 * be shown to the customer.
			 *
			 * @since 1.0.0
			 *
			 * @param int $request_id Request ID.
			 * @param int $coupon_id  WooCommerce coupon ID.
			 */
			do_action( 'dhyan_returns_credit_issued', $request->get_id(), $credit->get_coupon_id() );
		}

		/**
		 * Fires after every recorded store credit of a return request: a
		 * coupon (destination `coupon`, reference = the coupon ID), or a
		 * credit an extension recorded through
		 * `dhyan_returns_pre_issue_store_credit`.
		 *
		 * @since 1.1.0
		 *
		 * @param int    $request_id   Request ID.
		 * @param string $destination  `coupon` or the extension's destination key.
		 * @param int    $reference_id Coupon ID, or the extension's reference ID.
		 */
		do_action( 'dhyan_returns_credit_recorded', $request->get_id(), $credit->get_destination(), $credit->get_reference_id() );
	}

	/**
	 * The coupon with a request's code in any status but deleted.
	 *
	 * `wc_get_coupon_id_by_code()` finds published coupons only; a coupon the
	 * merchant trashed (or set to draft, pending, private or scheduled) still
	 * means "this request's credit was issued" — otherwise a retry after a
	 * crash between the coupon save and its event would issue a second one
	 * (M13-lite). A coupon deleted permanently is gone and is not found.
	 *
	 * @param string $code Coupon code of the request (CouponCode::for_request()).
	 */
	public static function find_coupon_id( string $code ): int {
		$id = (int) wc_get_coupon_id_by_code( $code );
		if ( $id > 0 || '' === $code ) {
			return $id;
		}

		$ids = get_posts(
			array(
				'post_type'      => 'shop_coupon',
				'post_status'    => array( 'publish', 'future', 'draft', 'pending', 'private', 'trash' ),
				'title'          => $code,
				'fields'         => 'ids',
				'posts_per_page' => 1,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'no_found_rows'  => true,
			)
		);

		return array() !== $ids ? (int) $ids[0] : 0;
	}

	/**
	 * Complete the request when it is still approved or received, as the
	 * same actor that issued the credit.
	 *
	 * @param ReturnRequest $request Request (status as read under the lock).
	 * @param string        $actor   Actor::MERCHANT or Actor::SYSTEM.
	 * @throws ValidationException When the transition is refused.
	 */
	private function complete_if_open( ReturnRequest $request, string $actor ): void {
		if ( ! in_array( $request->get_status(), TransitionRules::SETTLEABLE, true ) ) {
			return;
		}

		if ( Actor::SYSTEM === $actor ) {
			$this->service->system_complete( $request->get_id() );
			return;
		}

		$this->service->complete( $request->get_id() );
	}

	/**
	 * Log a fixed message without personal data or the coupon code.
	 *
	 * @param string $message Message.
	 */
	private static function log( string $message ): void {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->warning( $message, array( 'source' => 'dhyan-returns' ) );
		}
	}
}
