<?php
/**
 * Creating return requests.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Requests;

use DateTimeImmutable;
use DateTimeZone;
use DhyanSoftware\Returns\Access\Capability;
use DhyanSoftware\Returns\Access\GuestSession;
use DhyanSoftware\Returns\Access\Ownership;
use DhyanSoftware\Returns\Domain\Actor;
use DhyanSoftware\Returns\Domain\RequestEvent;
use DhyanSoftware\Returns\Domain\RequestItem;
use DhyanSoftware\Returns\Domain\RequestType;
use DhyanSoftware\Returns\Domain\Resolution;
use DhyanSoftware\Returns\Domain\ReturnRequest;
use DhyanSoftware\Returns\Domain\RowFormat;
use DhyanSoftware\Returns\Domain\Status;
use DhyanSoftware\Returns\Eligibility\EligibilityService;
use DhyanSoftware\Returns\Integrations\CoreWithdrawal;
use DhyanSoftware\Returns\Integrations\WithdrawalRules;
use DhyanSoftware\Returns\Persistence\EventRepository;
use DhyanSoftware\Returns\Persistence\ItemRepository;
use DhyanSoftware\Returns\Persistence\OrderLock;
use DhyanSoftware\Returns\Persistence\RequestRepository;
use DhyanSoftware\Returns\Persistence\Transaction;
use DhyanSoftware\Returns\Portal\Labels;
use DhyanSoftware\Returns\Settings\SettingsStore;

defined( 'ABSPATH' ) || exit;

/**
 * Creates policy return requests (M5) and moves them through the M1 state
 * machine (M6): approve, reject, mark received, complete, cancel by the
 * customer, and change of resolution by the merchant. Records a WooCommerce
 * order withdrawal request as a `withdrawal` request (M10, merchant only).
 *
 * Every transition takes the per-order lock, reloads the request from the
 * database, checks `Domain\Status` and `TransitionRules`, and writes the new
 * status with a compare-and-set update plus its events in one transaction.
 * The order note and `dhyan_returns_status_changed` follow after the commit.
 * Merchant methods check the capability here (defence in depth; the admin
 * screens of M8 check again); the customer cancel checks ownership.
 *
 * For `create()` the caller (the portal) has already proven ownership of the
 * order through `Access\Ownership`; this service re-checks everything that
 * decides what may be returned, on the server, at submit time.
 */
final class RequestService {

	/**
	 * Eligibility.
	 *
	 * @var EligibilityService
	 */
	private EligibilityService $eligibility;

	/**
	 * Settings.
	 *
	 * @var SettingsStore
	 */
	private SettingsStore $settings;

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
	 * Rules.
	 *
	 * @var RequestValidator
	 */
	private RequestValidator $validator;

	/**
	 * Per-order lock around the re-check and the insert.
	 *
	 * @var OrderLock
	 */
	private OrderLock $lock;

	/**
	 * Ownership (customer cancel).
	 *
	 * @var Ownership
	 */
	private Ownership $ownership;

	/**
	 * WooCommerce's order withdrawal feature (M10).
	 *
	 * @var CoreWithdrawal
	 */
	private CoreWithdrawal $withdrawals;

	/**
	 * Constructor.
	 *
	 * @param EligibilityService|null $eligibility Eligibility.
	 * @param SettingsStore|null      $settings    Settings.
	 * @param RequestRepository|null  $requests    Request storage.
	 * @param ItemRepository|null     $items       Item storage.
	 * @param EventRepository|null    $events      Event storage.
	 * @param RequestValidator|null   $validator   Rules.
	 * @param OrderLock|null          $lock        Per-order lock.
	 * @param Ownership|null          $ownership   Ownership (customer cancel).
	 * @param CoreWithdrawal|null     $withdrawals WooCommerce's order withdrawal feature.
	 */
	public function __construct(
		?EligibilityService $eligibility = null,
		?SettingsStore $settings = null,
		?RequestRepository $requests = null,
		?ItemRepository $items = null,
		?EventRepository $events = null,
		?RequestValidator $validator = null,
		?OrderLock $lock = null,
		?Ownership $ownership = null,
		?CoreWithdrawal $withdrawals = null
	) {
		$this->settings    = $settings ?? new SettingsStore();
		$this->items       = $items ?? new ItemRepository();
		$this->eligibility = $eligibility ?? new EligibilityService( $this->settings, $this->items );
		$this->requests    = $requests ?? new RequestRepository();
		$this->events      = $events ?? new EventRepository();
		$this->validator   = $validator ?? new RequestValidator();
		$this->lock        = $lock ?? new OrderLock();
		$this->ownership   = $ownership ?? new Ownership();
		$this->withdrawals = $withdrawals ?? new CoreWithdrawal();
	}

	/**
	 * Approve a request (merchant). A message, when given, is stored as a
	 * customer-visible message event (emailed in M7).
	 *
	 * @param int    $request_id Request ID.
	 * @param string $message    Message to the customer (optional, at most 2000 characters).
	 * @throws AuthorizationException When the current user may not manage returns.
	 * @throws ValidationException When the transition is refused or the order is busy; nothing was written.
	 */
	public function approve( int $request_id, string $message = '' ): ReturnRequest {
		self::require_merchant();

		return $this->transition( $request_id, Status::APPROVED, Actor::MERCHANT, self::clean_text( $message ), RequestEvent::TYPE_MESSAGE, false );
	}

	/**
	 * Reject a request (merchant). The reason is required and is stored as a
	 * customer-visible message event.
	 *
	 * @param int    $request_id Request ID.
	 * @param string $reason     Reason shown to the customer (1 to 2000 characters).
	 * @throws AuthorizationException When the current user may not manage returns.
	 * @throws ValidationException When the transition is refused, the reason is missing or the order is busy.
	 */
	public function reject( int $request_id, string $reason ): ReturnRequest {
		self::require_merchant();

		return $this->transition( $request_id, Status::REJECTED, Actor::MERCHANT, self::clean_text( $reason ), RequestEvent::TYPE_MESSAGE, true );
	}

	/**
	 * Mark the items of an approved request as received (merchant). A note,
	 * when given, is private.
	 *
	 * @param int    $request_id Request ID.
	 * @param string $note       Private note (optional).
	 * @throws AuthorizationException When the current user may not manage returns.
	 * @throws ValidationException When the transition is refused or the order is busy.
	 */
	public function mark_received( int $request_id, string $note = '' ): ReturnRequest {
		self::require_merchant();

		return $this->transition( $request_id, Status::RECEIVED, Actor::MERCHANT, self::clean_text( $note ), RequestEvent::TYPE_NOTE, false );
	}

	/**
	 * Complete a request (merchant).
	 *
	 * Allowed without a resolution action only for an exchange (recorded,
	 * fulfilled by the merchant by hand; a note is then a customer-visible
	 * message), otherwise only once the refund or store credit of the request
	 * is recorded (RefundService and StoreCreditService call this). A note on
	 * a refund or store credit completion is private.
	 *
	 * @param int    $request_id Request ID.
	 * @param string $note       Note (optional).
	 * @throws AuthorizationException When the current user may not manage returns.
	 * @throws ValidationException When the transition is refused (`resolution_pending` before a refund or credit) or the order is busy.
	 */
	public function complete( int $request_id, string $note = '' ): ReturnRequest {
		self::require_merchant();

		return $this->transition( $request_id, Status::COMPLETED, Actor::MERCHANT, self::clean_text( $note ), RequestEvent::TYPE_NOTE, false );
	}

	/**
	 * Approve a request as the store itself (`Actor::SYSTEM`, actor ID 0):
	 * no capability check. For code that acts for the store without a
	 * merchant (scheduled jobs, rules), reached through
	 * `Api\SystemActions::approve()`; never from a request handler. The same
	 * code path as approve(): order lock, fresh read, state machine,
	 * compare-and-set, events, order note, `dhyan_returns_status_changed`.
	 *
	 * @since 1.1.0
	 *
	 * @param int    $request_id Request ID.
	 * @param string $message    Message to the customer (optional, at most 2000 characters).
	 * @throws ValidationException When the transition is refused or the order is busy; nothing was written.
	 */
	public function system_approve( int $request_id, string $message = '' ): ReturnRequest {
		return $this->transition( $request_id, Status::APPROVED, Actor::SYSTEM, self::clean_text( $message ), RequestEvent::TYPE_MESSAGE, false );
	}

	/**
	 * Complete a request as the store itself (`Actor::SYSTEM`, actor ID 0):
	 * no capability check, otherwise the rules of complete() (a refund or
	 * store credit must be recorded first, except for an exchange). Reached
	 * through `Api\SystemActions::complete()` and the store credit path of
	 * `Api\SystemActions::issue_store_credit()`; never from a request handler.
	 *
	 * @since 1.1.0
	 *
	 * @param int    $request_id Request ID.
	 * @param string $note       Note (optional).
	 * @throws ValidationException When the transition is refused or the order is busy.
	 */
	public function system_complete( int $request_id, string $note = '' ): ReturnRequest {
		return $this->transition( $request_id, Status::COMPLETED, Actor::SYSTEM, self::clean_text( $note ), RequestEvent::TYPE_NOTE, false );
	}

	/**
	 * Cancel a request on behalf of its owner, while it is still `requested`.
	 *
	 * Authorized by ownership (the logged-in customer of the order, or a guest
	 * session bound to the order and its billing email) — never by a nonce.
	 *
	 * @param int               $request_id Request ID.
	 * @param GuestSession|null $session    Guest session, if any.
	 * @throws AuthorizationException When the visitor does not own the request.
	 * @throws ValidationException When the request is not found, is no longer `requested`, or the order is busy.
	 */
	public function cancel_by_customer( int $request_id, ?GuestSession $session ): ReturnRequest {
		$request = $this->requests->find_by_id( $request_id );
		if ( null === $request ) {
			$invalid = new ValidationException( ActionError::errors( ActionError::NOT_FOUND ) );
			throw $invalid;
		}
		if ( ! $this->ownership->can_access_request( $request, $session ) ) {
			$denied = new AuthorizationException();
			throw $denied;
		}

		return $this->transition( $request_id, Status::CANCELLED, Actor::CUSTOMER, '', RequestEvent::TYPE_NOTE, false );
	}

	/**
	 * Change the resolution of an open request (merchant), for example from
	 * exchange to refund before refunding. Refused once a refund or store
	 * credit is recorded.
	 *
	 * @param int    $request_id Request ID.
	 * @param string $resolution New resolution (a Resolution constant).
	 * @throws AuthorizationException When the current user may not manage returns.
	 * @throws ValidationException When the change is refused or the order is busy.
	 */
	public function change_resolution( int $request_id, string $resolution ): ReturnRequest {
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
			$fresh = $this->requests->find_by_id_fresh( $request_id );
			if ( null === $fresh ) {
				$invalid = new ValidationException( ActionError::errors( ActionError::NOT_FOUND ) );
				throw $invalid;
			}

			$from  = $fresh->get_resolution();
			$codes = TransitionRules::check_resolution_change( $fresh->get_status(), $from, $resolution, $this->is_settled( $request_id ) );
			if ( array() !== $codes ) {
				$invalid = new ValidationException( ActionError::errors( $codes[0] ) );
				throw $invalid;
			}

			Transaction::run(
				function () use ( $fresh, $from, $resolution ): void {
					$changed = $this->requests->update_if(
						$fresh->get_id(),
						array(
							'status'     => $fresh->get_status(),
							'resolution' => $from,
						),
						array( 'resolution' => $resolution )
					);
					if ( ! $changed ) {
						$invalid = new ValidationException( ActionError::errors( ActionError::CHANGED ) );
						throw $invalid;
					}
					$this->events->append(
						RequestEvent::create(
							$fresh->get_id(),
							RequestEvent::TYPE_SYSTEM,
							RequestEvent::VISIBILITY_PRIVATE,
							Actor::MERCHANT,
							get_current_user_id(),
							'',
							array(
								'resolution_from' => $from,
								'resolution_to'   => $resolution,
							)
						)
					);
				}
			);
		} finally {
			$this->lock->release( $order_id );
		}

		$order = wc_get_order( $order_id );
		if ( $order instanceof \WC_Order ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: return request number, 2: outcome, for example "Refund". */
					__( 'Return request %1$s: outcome changed to %2$s.', 'dhyan-returns' ),
					$fresh->get_number(),
					Labels::resolution( $resolution )
				)
			);
		}

		return $this->requests->find_by_id_fresh( $request_id ) ?? $fresh;
	}

	/**
	 * Whether a refund or a store credit is recorded for a request.
	 *
	 * @param int $request_id Request ID.
	 */
	public function is_settled( int $request_id ): bool {
		return array() !== $this->events->find_by_request_and_type( $request_id, RequestEvent::TYPE_REFUND )
			|| array() !== $this->events->find_by_request_and_type( $request_id, RequestEvent::TYPE_CREDIT );
	}

	/**
	 * The one code path of every status change.
	 *
	 * @param int    $request_id    Request ID.
	 * @param string $to            Target status.
	 * @param string $actor         Actor constant.
	 * @param string $text          Sanitized message, reason or note.
	 * @param string $text_type     Event type of the text: TYPE_MESSAGE (customer-visible) or TYPE_NOTE (private).
	 * @param bool   $text_required Whether the text must not be empty.
	 * @throws ValidationException When the change is refused; nothing was written.
	 */
	private function transition( int $request_id, string $to, string $actor, string $text, string $text_type, bool $text_required ): ReturnRequest {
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
			$fresh = $this->requests->find_by_id_fresh( $request_id );
			if ( null === $fresh ) {
				$invalid = new ValidationException( ActionError::errors( ActionError::NOT_FOUND ) );
				throw $invalid;
			}

			$from    = $fresh->get_status();
			$settled = Status::COMPLETED === $to && $this->is_settled( $request_id );
			$codes   = TransitionRules::check( $from, $to, $actor, $fresh->get_resolution(), $settled, $text, $text_required );
			if ( array() !== $codes ) {
				$invalid = new ValidationException( ActionError::errors( $codes[0] ) );
				throw $invalid;
			}

			$events = $this->transition_events( $fresh, $from, $to, $actor, $text, $text_type, $settled );

			Transaction::run(
				function () use ( $fresh, $from, $to, $events ): void {
					$changes = array( 'status' => $to );
					if ( Status::is_final( $to ) ) {
						$changes['closed_at'] = (string) RowFormat::format_datetime( RowFormat::now() );
					}
					if ( ! $this->requests->update_if( $fresh->get_id(), array( 'status' => $from ), $changes ) ) {
						$invalid = new ValidationException( ActionError::errors( ActionError::CHANGED ) );
						throw $invalid;
					}
					foreach ( $events as $event ) {
						$this->events->append( $event );
					}
				}
			);
		} finally {
			$this->lock->release( $order_id );
		}

		$order = wc_get_order( $order_id );
		if ( $order instanceof \WC_Order ) {
			$order->add_order_note( self::order_note( $to, $fresh->get_number() ) );
		}

		/**
		 * Fires after a return request changed status (after the commit).
		 *
		 * Only IDs and codes are passed; load the request by ID if needed.
		 *
		 * @since 1.0.0
		 *
		 * @param int    $request_id Request ID.
		 * @param string $from       Previous status.
		 * @param string $to         New status.
		 * @param string $actor      Actor type (customer, merchant or system).
		 */
		do_action( 'dhyan_returns_status_changed', $request_id, $from, $to, $actor );

		return $this->requests->find_by_id_fresh( $request_id ) ?? $fresh;
	}

	/**
	 * Events of a transition: the status event, the text event when a text
	 * was given, and the exchange record when an exchange is completed.
	 *
	 * @param ReturnRequest $request   Request (fresh).
	 * @param string        $from      From.
	 * @param string        $to        To.
	 * @param string        $actor     Actor.
	 * @param string        $text      Text.
	 * @param string        $text_type Event type of the text.
	 * @param bool          $settled   Whether a refund or credit is recorded.
	 * @return RequestEvent[]
	 */
	private function transition_events( ReturnRequest $request, string $from, string $to, string $actor, string $text, string $text_type, bool $settled ): array {
		$actor_id = Actor::SYSTEM === $actor ? 0 : get_current_user_id();
		$exchange = Status::COMPLETED === $to && ! $settled && Resolution::EXCHANGE === $request->get_resolution();

		$events = array(
			RequestEvent::create(
				$request->get_id(),
				RequestEvent::TYPE_STATUS,
				RequestEvent::VISIBILITY_CUSTOMER,
				$actor,
				$actor_id,
				'',
				array(
					'from' => $from,
					'to'   => $to,
				)
			),
		);

		if ( '' !== $text ) {
			// An exchange completion note tells the customer what happens next; other notes are private.
			$type     = $exchange ? RequestEvent::TYPE_MESSAGE : $text_type;
			$events[] = RequestEvent::create(
				$request->get_id(),
				$type,
				RequestEvent::TYPE_MESSAGE === $type ? RequestEvent::VISIBILITY_CUSTOMER : RequestEvent::VISIBILITY_PRIVATE,
				$actor,
				$actor_id,
				$text
			);
		}

		if ( $exchange ) {
			$events[] = RequestEvent::create(
				$request->get_id(),
				RequestEvent::TYPE_SYSTEM,
				RequestEvent::VISIBILITY_PRIVATE,
				$actor,
				$actor_id,
				'',
				array( 'resolution' => Resolution::EXCHANGE )
			);
		}

		return $events;
	}

	/**
	 * The private order note of a transition: fixed text and the request number only.
	 *
	 * @param string $to     New status.
	 * @param string $number Request number.
	 */
	private static function order_note( string $to, string $number ): string {
		switch ( $to ) {
			case Status::APPROVED:
				/* translators: %s: return request number, for example R-000123. */
				return sprintf( __( 'Return request %s approved.', 'dhyan-returns' ), $number );
			case Status::REJECTED:
				/* translators: %s: return request number, for example R-000123. */
				return sprintf( __( 'Return request %s rejected.', 'dhyan-returns' ), $number );
			case Status::RECEIVED:
				/* translators: %s: return request number, for example R-000123. */
				return sprintf( __( 'Return request %s: returned items marked as received.', 'dhyan-returns' ), $number );
			case Status::CANCELLED:
				/* translators: %s: return request number, for example R-000123. */
				return sprintf( __( 'Return request %s cancelled by the customer.', 'dhyan-returns' ), $number );
			default:
				/* translators: %s: return request number, for example R-000123. */
				return sprintf( __( 'Return request %s completed.', 'dhyan-returns' ), $number );
		}
	}

	/**
	 * Sanitize a message, reason or note (plain text, line breaks kept).
	 *
	 * @param string $text Raw text.
	 */
	private static function clean_text( string $text ): string {
		return trim( sanitize_textarea_field( $text ) );
	}

	/**
	 * Stop unless the current user may manage returns.
	 *
	 * @throws AuthorizationException When not.
	 */
	private static function require_merchant(): void {
		if ( ! Capability::current_user_can_manage() ) {
			$denied = new AuthorizationException();
			throw $denied;
		}
	}

	/**
	 * Create a policy return request.
	 *
	 * `customer_email` is always the order's billing email (never input).
	 * The eligibility re-check and the insert run under a per-order database
	 * lock, so two submits arriving at the same moment cannot both pass the
	 * re-check; when the lock is not granted within its timeout nothing is
	 * stored (ValidationException `busy`). The request, its items and its
	 * first event are written in one transaction; the order note and
	 * `dhyan_returns_request_created` follow only after the commit and the
	 * release of the lock.
	 *
	 * @param \WC_Order                                                                             $order       Order the visitor owns.
	 * @param array<int, array{order_item_id: int, qty: int, reason_code: string, comment: string}> $lines       Lines (qty 0 lines already left out).
	 * @param string                                                                                $resolution  Chosen resolution.
	 * @param string                                                                                $source      ReturnRequest::SOURCE_ACCOUNT or SOURCE_GUEST.
	 * @param int                                                                                   $customer_id Order's customer (= current user) for `account`, 0 for `guest`.
	 * @param array<string|int, mixed>                                                              $context     The submitted form, sanitized, for `dhyan_returns_submission_errors` (since 1.1.0; never a nonce).
	 * @throws ValidationException When a rule is broken or the order is locked by another submit.
	 * @throws \RuntimeException When storage fails (rolled back: nothing was stored).
	 */
	public function create( \WC_Order $order, array $lines, string $resolution, string $source, int $customer_id, array $context = array() ): ReturnRequest {
		$order_id = (int) $order->get_id();

		if ( ! $this->lock->acquire( $order_id ) ) {
			$busy    = array(
				array(
					'code'    => RequestValidator::ERROR_BUSY,
					'item_id' => 0,
				),
			);
			$invalid = new ValidationException( $busy );
			throw $invalid;
		}

		try {
			// Validation and storage failures alike leave through here, after the lock is released.
			$request = $this->check_and_store( $order, $lines, $resolution, $source, $customer_id, $context );
		} finally {
			$this->lock->release( $order_id );
		}

		$order->add_order_note(
			sprintf(
				/* translators: %s: return request number, for example R-000123. */
				__( 'Return request %s submitted by the customer.', 'dhyan-returns' ),
				$request->get_number()
			)
		);

		/**
		 * Fires after a return request, its items and its first event are stored.
		 *
		 * @since 1.0.0
		 *
		 * @param int $request_id Request ID.
		 * @param int $order_id   WooCommerce order ID.
		 */
		do_action( 'dhyan_returns_request_created', $request->get_id(), $request->get_order_id() );

		return $request;
	}

	/**
	 * Re-check eligibility and store request + items + first event (the caller holds the order lock).
	 *
	 * @param \WC_Order                                                                             $order       Order.
	 * @param array<int, array{order_item_id: int, qty: int, reason_code: string, comment: string}> $lines       Lines.
	 * @param string                                                                                $resolution  Resolution.
	 * @param string                                                                                $source      Source.
	 * @param int                                                                                   $customer_id Customer ID.
	 * @param array<string|int, mixed>                                                              $context     Submitted form (sanitized).
	 * @throws ValidationException When a rule is broken.
	 * @throws \RuntimeException When storage fails (rolled back).
	 */
	private function check_and_store( \WC_Order $order, array $lines, string $resolution, string $source, int $customer_id, array $context = array() ): ReturnRequest {
		$settings = $this->settings->get();
		$now      = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$result   = $this->eligibility->evaluate( $order, RequestType::POLICY_RETURN, $now );

		$errors = self::is_excluded_order( $order ) ? array(
			array(
				'code'    => RequestValidator::ERROR_ORDER_NOT_ELIGIBLE,
				'item_id' => 0,
			),
		) : $this->validator->validate(
			$result,
			$lines,
			$resolution,
			$source,
			$customer_id,
			(int) $order->get_customer_id(),
			get_current_user_id(),
			$settings
		);

		if ( array() === $errors ) {
			$errors = self::extension_errors( $order, $lines, $resolution, $context );
		}

		if ( array() !== $errors ) {
			$invalid = new ValidationException( $errors );
			throw $invalid;
		}

		$request = ReturnRequest::create(
			RequestType::POLICY_RETURN,
			(int) $order->get_id(),
			$customer_id,
			substr( (string) $order->get_billing_email(), 0, 190 ),
			$resolution,
			$source,
			(string) $order->get_currency()
		);

		$items = array();
		foreach ( $lines as $line ) {
			$order_item = $order->get_item( (int) $line['order_item_id'] );
			$product_id = $order_item instanceof \WC_Order_Item_Product ? (int) $order_item->get_product_id() : 0;
			$variation  = $order_item instanceof \WC_Order_Item_Product ? (int) $order_item->get_variation_id() : 0;

			$items[] = RequestItem::create(
				(int) $line['order_item_id'],
				$product_id,
				$variation,
				(int) $line['qty'],
				(string) $line['reason_code'],
				(string) $line['comment']
			);
		}

		try {
			Transaction::run(
				function () use ( $request, $items ): void {
					$this->requests->insert( $request );
					$this->items->insert_many( $request->get_id(), $items );
					$this->events->append(
						RequestEvent::create(
							$request->get_id(),
							RequestEvent::TYPE_STATUS,
							RequestEvent::VISIBILITY_CUSTOMER,
							Actor::CUSTOMER,
							$request->get_customer_id(),
							'',
							array( 'to' => Status::REQUESTED )
						)
					);
				}
			);
		} catch ( \RuntimeException $e ) {
			$failure = new \RuntimeException( 'The return request could not be stored.', 0, $e );
			throw $failure;
		}

		return $request;
	}

	/**
	 * Record a WooCommerce order withdrawal request as a request of type
	 * `withdrawal` (merchant, M10).
	 *
	 * WooCommerce's form stores no items (the customer names them in free
	 * text, which only reaches the store by email), so the merchant chooses
	 * the items, the outcome and the date they were informed. The request
	 * starts in `requested`, like every request; nothing is refunded and no
	 * physical return is assumed. `due_by` is the "reimburse by" date (14 days
	 * after the informed date, WithdrawalRules::reimburse_by()), stored to help
	 * the merchant plan and never enforced. The store's return policy (window,
	 * order status, final sale, allowed outcomes) does not apply; only the
	 * quantities still left in the order do.
	 *
	 * Refused unless the companion is shown (WooCommerce has the feature as
	 * expected), the order carries WooCommerce's withdrawal mark and none of
	 * the order's requests was recorded from it yet. The checks and the
	 * insert run under the per-order lock; the request, its items and its
	 * first event are one transaction; the order note and
	 * `dhyan_returns_request_created` follow after the commit.
	 *
	 * @param int               $order_id   WooCommerce order ID.
	 * @param array<int, int>   $lines      Quantities by order item ID (above 0).
	 * @param string            $resolution Outcome (a Resolution constant).
	 * @param DateTimeImmutable $informed   Date the merchant was informed (midnight, site timezone).
	 * @throws AuthorizationException When the current user may not manage returns.
	 * @throws ValidationException When a check fails or the order is busy; nothing was written.
	 * @throws \RuntimeException When storage fails (rolled back: nothing was stored).
	 */
	public function create_withdrawal( int $order_id, array $lines, string $resolution, DateTimeImmutable $informed ): ReturnRequest {
		self::require_merchant();

		if ( $order_id < 1 || ! $this->withdrawals->is_shown() ) {
			$invalid = new ValidationException( ActionError::errors( ActionError::WITHDRAWAL_MISSING ) );
			throw $invalid;
		}

		if ( ! $this->lock->acquire( $order_id ) ) {
			$invalid = new ValidationException( ActionError::errors( ActionError::BUSY ) );
			throw $invalid;
		}

		try {
			$request = $this->check_and_store_withdrawal( $order_id, $lines, $resolution, $informed );
		} finally {
			$this->lock->release( $order_id );
		}

		$order = wc_get_order( $order_id );
		if ( $order instanceof \WC_Order ) {
			$due = $request->get_due_by();
			$order->add_order_note(
				sprintf(
					/* translators: 1: return request number, for example R-000123, 2: date. */
					__( 'WooCommerce order withdrawal request recorded as return request %1$s (reimburse by %2$s).', 'dhyan-returns' ),
					$request->get_number(),
					null === $due ? '' : (string) wp_date( (string) get_option( 'date_format' ), $due->getTimestamp() )
				)
			);
		}

		/** This action is documented in RequestService::create(). */
		do_action( 'dhyan_returns_request_created', $request->get_id(), $request->get_order_id() );

		return $request;
	}

	/**
	 * The checks and the insert of create_withdrawal() (the caller holds the order lock).
	 *
	 * @param int               $order_id   Order ID.
	 * @param array<int, int>   $lines      Quantities by order item ID.
	 * @param string            $resolution Outcome.
	 * @param DateTimeImmutable $informed   Informed date.
	 * @throws ValidationException When a check fails.
	 * @throws \RuntimeException When storage fails (rolled back).
	 */
	private function check_and_store_withdrawal( int $order_id, array $lines, string $resolution, DateTimeImmutable $informed ): ReturnRequest {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			$invalid = new ValidationException( ActionError::errors( ActionError::ORDER_MISSING ) );
			throw $invalid;
		}

		if ( ! $this->withdrawals->is_requested( $order ) ) {
			$invalid = new ValidationException( ActionError::errors( ActionError::WITHDRAWAL_MISSING ) );
			throw $invalid;
		}

		if ( array() !== $this->requests->find_withdrawals_by_order_ids( array( $order_id ) ) ) {
			$invalid = new ValidationException( ActionError::errors( ActionError::WITHDRAWAL_EXISTS ) );
			throw $invalid;
		}

		$now     = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$created = $order->get_date_created();
		if ( ! WithdrawalRules::informed_date_ok( $informed, null === $created ? null : new DateTimeImmutable( '@' . $created->getTimestamp() ), $now ) ) {
			$invalid = new ValidationException( ActionError::errors( ActionError::INFORMED_DATE_INVALID ) );
			throw $invalid;
		}

		$errors = WithdrawalRules::validate( $this->eligibility->evaluate( $order, RequestType::WITHDRAWAL, $now ), $lines, $resolution );
		if ( array() !== $errors ) {
			$invalid = new ValidationException( $errors );
			throw $invalid;
		}

		$request = ReturnRequest::create(
			RequestType::WITHDRAWAL,
			$order_id,
			max( 0, (int) $order->get_customer_id() ),
			substr( (string) $order->get_billing_email(), 0, 190 ),
			$resolution,
			ReturnRequest::SOURCE_WITHDRAWAL,
			(string) $order->get_currency(),
			array( 'informed_on' => $informed->format( 'Y-m-d' ) )
		);
		$request->set_due_by( WithdrawalRules::reimburse_by( $informed )->setTimezone( new DateTimeZone( 'UTC' ) ) );

		$items = array();
		foreach ( $lines as $item_id => $qty ) {
			$order_item = $order->get_item( (int) $item_id );
			$items[]    = RequestItem::create(
				(int) $item_id,
				$order_item instanceof \WC_Order_Item_Product ? (int) $order_item->get_product_id() : 0,
				$order_item instanceof \WC_Order_Item_Product ? (int) $order_item->get_variation_id() : 0,
				(int) $qty
			);
		}

		try {
			Transaction::run(
				function () use ( $request, $items ): void {
					$this->requests->insert( $request );
					$this->items->insert_many( $request->get_id(), $items );
					$this->events->append(
						RequestEvent::create(
							$request->get_id(),
							RequestEvent::TYPE_STATUS,
							RequestEvent::VISIBILITY_CUSTOMER,
							Actor::MERCHANT,
							get_current_user_id(),
							'',
							array( 'to' => Status::REQUESTED )
						)
					);
				}
			);
		} catch ( \RuntimeException $e ) {
			$failure = new \RuntimeException( 'The withdrawal request could not be stored.', 0, $e );
			throw $failure;
		}

		return $request;
	}

	/**
	 * Errors an extension adds to a submit that passed the plugin's own
	 * rules (`dhyan_returns_submission_errors`, under the order lock). Only
	 * entries with an allow-listed code (the plugin's own or one registered
	 * through `dhyan_returns_error_messages`) and an order item ID of this
	 * order (or 0) are kept; any other value counts as no error.
	 *
	 * @param \WC_Order                                                                             $order      Order.
	 * @param array<int, array{order_item_id: int, qty: int, reason_code: string, comment: string}> $lines      Lines.
	 * @param string                                                                                $resolution Resolution.
	 * @param array<string|int, mixed>                                                              $context    Submitted form (sanitized).
	 * @return array<int, array{code: string, item_id: int}>
	 */
	private static function extension_errors( \WC_Order $order, array $lines, string $resolution, array $context ): array {
		/**
		 * Filters the errors of a return request submit after the plugin's own
		 * checks found none, under the order lock, before anything is stored.
		 *
		 * Add `array{ code: string, item_id: int }` entries to refuse the
		 * submit exactly like the plugin's own errors (the form is shown again
		 * with the typed values, nothing is stored). `code` must be one of the
		 * plugin's error codes or a code registered with
		 * `dhyan_returns_error_messages`; `item_id` an order item ID of this
		 * order, or 0 for the whole form. Other entries are dropped; a value
		 * that is not an array counts as no error.
		 *
		 * @since 1.1.0
		 *
		 * @param array<int, array{code: string, item_id: int}>                                         $errors     No errors (empty).
		 * @param \WC_Order                                                                             $order      Order.
		 * @param array<int, array{order_item_id: int, qty: int, reason_code: string, comment: string}> $lines      Requested lines (quantity 0 left out).
		 * @param string                                                                                $resolution Chosen outcome.
		 * @param array<string|int, mixed>                                                              $context    The submitted form, sanitized (no nonce).
		 */
		$filtered = apply_filters( 'dhyan_returns_submission_errors', array(), $order, $lines, $resolution, $context );

		$item_ids = array();
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$item_ids[] = (int) $item->get_id();
		}

		return \DhyanSoftware\Returns\Portal\Notices::extension_errors( $filtered, \DhyanSoftware\Returns\Portal\Labels::error_codes(), $item_ids );
	}

	/**
	 * Orders the portal never offers: WooCommerce Subscriptions renewal orders
	 * (not supported in 1.0, planning doc 09 §5; feature-detected).
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function is_excluded_order( \WC_Order $order ): bool {
		return function_exists( 'wcs_order_contains_renewal' ) && (bool) wcs_order_contains_renewal( $order );
	}
}
