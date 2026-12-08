<?php
/**
 * Who owns an order.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Access;

use DateTimeImmutable;
use DhyanSoftware\Returns\Domain\ReturnRequest;

defined( 'ABSPATH' ) || exit;

/**
 * Customer-side authorization (security strategy §2). Merchants are not
 * covered here: they use `Capability`. Nonces are never authorization; every
 * customer handler calls this.
 *
 * Access to an order is granted when
 * (a) the current user is logged in and is the order's customer (ID > 0), or
 * (b) a valid guest session is bound to this order ID and its email hash still
 *     equals the HMAC of the order's current billing email.
 * Refunds are never accessible.
 */
final class Ownership {

	/**
	 * Email hasher.
	 *
	 * @var EmailHasher
	 */
	private EmailHasher $hasher;

	/**
	 * Clock.
	 *
	 * @var Clock
	 */
	private Clock $clock;

	/**
	 * Constructor.
	 *
	 * @param EmailHasher|null $hasher Email hasher.
	 * @param Clock|null       $clock  Clock.
	 */
	public function __construct( ?EmailHasher $hasher = null, ?Clock $clock = null ) {
		$this->hasher = $hasher ?? new EmailHasher();
		$this->clock  = $clock ?? new SystemClock();
	}

	/**
	 * Whether the visitor may see and act on this order as its customer.
	 *
	 * @param \WC_Abstract_Order $order   Order (a refund is always refused).
	 * @param GuestSession|null  $session Verified guest session, if any (GuestSession::current()).
	 */
	public function can_access_order( \WC_Abstract_Order $order, ?GuestSession $session ): bool {
		if ( ! $order instanceof \WC_Order ) {
			return false;
		}

		if ( self::is_customer( get_current_user_id(), (int) $order->get_customer_id() ) ) {
			return true;
		}

		if ( null === $session ) {
			return false;
		}

		$billing_email = EmailHasher::normalise( (string) $order->get_billing_email() );
		$order_hash    = '' === $billing_email ? '' : $this->hasher->hash( $billing_email );

		return self::session_allows( $session, (int) $order->get_id(), $order_hash, $this->clock->now() );
	}

	/**
	 * Whether the visitor may see and act on a request (through its order).
	 *
	 * @param ReturnRequest     $request Request.
	 * @param GuestSession|null $session Verified guest session, if any.
	 */
	public function can_access_request( ReturnRequest $request, ?GuestSession $session = null ): bool {
		$order_id = $request->get_order_id();
		$order    = $order_id > 0 ? wc_get_order( $order_id ) : false;

		if ( ! $order instanceof \WC_Order ) {
			return false;
		}

		return $this->can_access_order( $order, $session );
	}

	/**
	 * Rule (a): a logged-in user who is the order's customer.
	 *
	 * @param int $user_id     Current user ID (0 when logged out).
	 * @param int $customer_id Order's customer ID (0 for a guest order).
	 */
	public static function is_customer( int $user_id, int $customer_id ): bool {
		return $user_id > 0 && $customer_id > 0 && $user_id === $customer_id;
	}

	/**
	 * Rule (b): a guest session bound to this order and its current billing email.
	 *
	 * @param GuestSession      $session    Guest session.
	 * @param int               $order_id   Order ID.
	 * @param string            $order_hash HMAC of the order's current billing email (empty when it has none).
	 * @param DateTimeImmutable $now        Current time.
	 */
	public static function session_allows( GuestSession $session, int $order_id, string $order_hash, DateTimeImmutable $now ): bool {
		if ( $order_id < 1 || $session->get_order_id() !== $order_id || $session->is_expired_at( $now ) ) {
			return false;
		}

		return EmailHasher::equals( $order_hash, $session->get_email_hash() );
	}
}
