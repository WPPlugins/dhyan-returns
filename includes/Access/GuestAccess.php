<?php
/**
 * Guest access: order lookup, access links, start-a-return links, sessions.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Access;

use DateInterval;
use DateTimeImmutable;
use DhyanSoftware\Returns\Domain\RequestType;
use DhyanSoftware\Returns\Eligibility\EligibilityService;
use DhyanSoftware\Returns\Persistence\RequestRepository;
use DhyanSoftware\Returns\Persistence\TokenRepository;

defined( 'ABSPATH' ) || exit;

/**
 * The guest flow of security strategy §3.
 *
 * 1. `request_access()`: order number + billing email. Rate limits first, then
 *    the lookup; on a match for an order with something to return (or an
 *    existing request) a single-use 60-minute token is issued. The caller
 *    emails it (M5/M7) and shows the same message whatever the outcome.
 * 2. `redeem_access_token()`: verifies and uses the token, re-checks the
 *    billing email and starts a 30-minute guest session.
 * 3. `issue_start_link()` / `redeem_start_link()`: the link in the
 *    Completed-order email, valid until the end of the return window.
 *
 * Tokens are 32 random bytes, stored only as SHA-256 and bound to the order ID
 * and the HMAC of its billing email. No raw token, session ID, email or IP is
 * logged, stored, cached or passed to a hook by this class. Nothing here sends
 * email or cookies: the portal (M5) does that with the returned grants.
 */
final class GuestAccess {

	public const ACCESS_LIFETIME         = 3600;
	public const UNLIMITED_LINK_LIFETIME = 'P365D';
	public const MAX_ORDER_NUMBER_LENGTH = 64;
	public const MAX_EMAIL_LENGTH        = 254;

	/**
	 * Token storage.
	 *
	 * @var TokenRepository
	 */
	private TokenRepository $tokens;

	/**
	 * Request storage.
	 *
	 * @var RequestRepository
	 */
	private RequestRepository $requests;

	/**
	 * Eligibility.
	 *
	 * @var EligibilityService
	 */
	private EligibilityService $eligibility;

	/**
	 * Rate limiter.
	 *
	 * @var RateLimiter
	 */
	private RateLimiter $limiter;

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
	 * Random source.
	 *
	 * @var RandomSource
	 */
	private RandomSource $random;

	/**
	 * Constructor. Reads nothing (the secret is read on first use).
	 *
	 * @param TokenRepository|null    $tokens      Token storage.
	 * @param RequestRepository|null  $requests    Request storage.
	 * @param EligibilityService|null $eligibility Eligibility.
	 * @param RateLimiter|null        $limiter     Rate limiter.
	 * @param EmailHasher|null        $hasher      Email hasher.
	 * @param Clock|null              $clock       Clock.
	 * @param RandomSource|null       $random      Random source.
	 */
	public function __construct(
		?TokenRepository $tokens = null,
		?RequestRepository $requests = null,
		?EligibilityService $eligibility = null,
		?RateLimiter $limiter = null,
		?EmailHasher $hasher = null,
		?Clock $clock = null,
		?RandomSource $random = null
	) {
		$secret            = new SiteSecret();
		$this->clock       = $clock ?? new SystemClock();
		$this->tokens      = $tokens ?? new TokenRepository();
		$this->requests    = $requests ?? new RequestRepository();
		$this->eligibility = $eligibility ?? new EligibilityService();
		$this->limiter     = $limiter ?? new RateLimiter( null, $secret, $this->clock );
		$this->hasher      = $hasher ?? new EmailHasher( $secret );
		$this->random      = $random ?? new SystemRandom();
	}

	/**
	 * A guest asks for access to an order with its number and billing email.
	 *
	 * `no_match` is returned alike for an unknown order, a refund, a wrong email
	 * and an order with nothing to return and no request; the email HMAC is
	 * always computed so an unknown order is not a cheaper path.
	 *
	 * @param string $order_number Order number as entered (unslashed).
	 * @param string $email        Billing email as entered (unslashed).
	 * @throws \RuntimeException When the token cannot be stored.
	 */
	public function request_access( string $order_number, string $email ): AccessOutcome {
		$email      = self::clean_email( $email );
		$email_hash = $this->hasher->hash( $email );
		$order_id   = self::resolve_order_id( $order_number );

		// Rate limits first; every attempt counts, matching or not, so
		// `rate_limited` never depends on whether the details match.
		if ( ! $this->limiter->attempt( $email, $order_id, ClientIp::get() ) ) {
			return AccessOutcome::rate_limited();
		}

		$order       = $order_id > 0 ? wc_get_order( $order_id ) : false;
		$order_email = $order instanceof \WC_Order ? EmailHasher::normalise( (string) $order->get_billing_email() ) : '';
		$order_hash  = $this->hasher->hash( $order_email );

		$matches = '' !== $email && '' !== $order_email && EmailHasher::equals( $order_hash, $email_hash );
		if ( ! $order instanceof \WC_Order || ! $matches ) {
			return AccessOutcome::no_match();
		}

		// The per-email link bucket fills only after real matches, so a full
		// bucket answers `no_match` (not `rate_limited`): a distinct answer
		// would tell a prober that this email owns this order (M4 review).
		if ( ! $this->limiter->can_issue_link( $email ) ) {
			return AccessOutcome::no_match();
		}

		if ( ! $this->has_returnable_items( $order ) && array() === $this->requests->find_by_order_id( $order->get_id() ) ) {
			return AccessOutcome::no_match();
		}

		$expires_at = $this->clock->now()->add( new DateInterval( 'PT' . self::ACCESS_LIFETIME . 'S' ) );
		$raw        = $this->issue( TokenRepository::PURPOSE_GUEST_ACCESS, $order->get_id(), $order_hash, $expires_at );

		$this->limiter->record_link( $email );

		return AccessOutcome::sent( new AccessGrant( $order->get_id(), $raw, $expires_at ) );
	}

	/**
	 * A guest opens an access link: verify, use the token once, start a session.
	 *
	 * @param string $raw Raw token from the link.
	 * @throws \RuntimeException When the session cannot be stored.
	 */
	public function redeem_access_token( string $raw ): ?GuestSessionGrant {
		$row = $this->find( $raw, TokenRepository::PURPOSE_GUEST_ACCESS );
		if ( null === $row ) {
			return null;
		}

		// Atomic: of two parallel redeems only one succeeds.
		if ( ! $this->tokens->mark_used( $row['id'] ) ) {
			return null;
		}

		if ( ! $this->still_bound( $row['order_id'], $row['email_hash'] ) ) {
			return null;
		}

		return $this->start_session( $row['order_id'], $row['email_hash'] );
	}

	/**
	 * A start-a-return link for the Completed-order email.
	 *
	 * Issued only when the order has something to return under the store
	 * policy; valid until the end of the return window (365 days when the
	 * window is unlimited).
	 *
	 * @param \WC_Order $order Order.
	 * @throws \RuntimeException When the token cannot be stored.
	 */
	public function issue_start_link( \WC_Order $order ): ?StartLinkGrant {
		$order_email = EmailHasher::normalise( (string) $order->get_billing_email() );
		if ( '' === $order_email || $order->get_id() < 1 ) {
			return null;
		}

		$now    = $this->clock->now();
		$result = $this->eligibility->evaluate( $order, RequestType::POLICY_RETURN, $now );
		if ( ! $result->has_returnable_items() ) {
			return null;
		}

		$expires_at = $result->get_window_ends_at() ?? $now->add( new DateInterval( self::UNLIMITED_LINK_LIFETIME ) );
		if ( $expires_at <= $now ) {
			return null;
		}

		$raw = $this->issue( TokenRepository::PURPOSE_START_LINK, $order->get_id(), $this->hasher->hash( $order_email ), $expires_at );

		return new StartLinkGrant( $order->get_id(), $raw, $expires_at );
	}

	/**
	 * A guest opens a start-a-return link: verify and start a session.
	 *
	 * The link stays valid until it expires (the customer may click it twice),
	 * so it is not marked used; it stops working when the billing email
	 * changes or the order's tokens are revoked.
	 *
	 * @param string $raw Raw token from the link.
	 * @throws \RuntimeException When the session cannot be stored.
	 */
	public function redeem_start_link( string $raw ): ?GuestSessionGrant {
		$row = $this->find( $raw, TokenRepository::PURPOSE_START_LINK );
		if ( null === $row || ! $this->still_bound( $row['order_id'], $row['email_hash'] ) ) {
			return null;
		}

		return $this->start_session( $row['order_id'], $row['email_hash'] );
	}

	/**
	 * A valid token row for a raw token, after the format check.
	 *
	 * @param string $raw     Raw token.
	 * @param string $purpose Token purpose.
	 * @return array{id: int, purpose: string, order_id: int, email_hash: string, expires_at: string, created_at: string}|null
	 */
	private function find( string $raw, string $purpose ): ?array {
		if ( ! Token::is_valid( $raw ) ) {
			return null;
		}

		$row = $this->tokens->find_valid_by_hash( Token::hash( $raw ), $purpose );

		return null !== $row && $row['order_id'] > 0 ? $row : null;
	}

	/**
	 * Whether the order still exists and its billing email still has this hash.
	 *
	 * @param int    $order_id   Order ID.
	 * @param string $email_hash Hash stored with the token.
	 */
	private function still_bound( int $order_id, string $email_hash ): bool {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return false;
		}

		$order_email = EmailHasher::normalise( (string) $order->get_billing_email() );

		return '' !== $order_email && EmailHasher::equals( $this->hasher->hash( $order_email ), $email_hash );
	}

	/**
	 * Start a guest session bound to an order and email hash.
	 *
	 * @param int    $order_id   Order ID.
	 * @param string $email_hash Email HMAC.
	 */
	private function start_session( int $order_id, string $email_hash ): GuestSessionGrant {
		$expires_at = $this->clock->now()->add( new DateInterval( 'PT' . GuestSession::LIFETIME . 'S' ) );
		$raw        = $this->issue( TokenRepository::PURPOSE_GUEST_SESSION, $order_id, $email_hash, $expires_at );

		return new GuestSessionGrant( $order_id, $raw, $expires_at );
	}

	/**
	 * Store a new token's hash and return the raw token.
	 *
	 * @param string            $purpose    Token purpose.
	 * @param int               $order_id   Order ID.
	 * @param string            $email_hash Email HMAC.
	 * @param DateTimeImmutable $expires_at Expiry.
	 */
	private function issue( string $purpose, int $order_id, string $email_hash, DateTimeImmutable $expires_at ): string {
		$raw = Token::generate( $this->random );
		$this->tokens->insert( $purpose, $order_id, $email_hash, Token::hash( $raw ), $expires_at );

		return $raw;
	}

	/**
	 * Whether the order has at least one unit returnable under the store policy.
	 *
	 * @param \WC_Order $order Order.
	 */
	private function has_returnable_items( \WC_Order $order ): bool {
		return $this->eligibility->evaluate( $order, RequestType::POLICY_RETURN, $this->clock->now() )->has_returnable_items();
	}

	/**
	 * Order ID for an order number, the way WooCommerce's order tracking does it
	 * (so sequential order number plugins keep working).
	 *
	 * @param string $order_number Order number as entered.
	 */
	private static function resolve_order_id( string $order_number ): int {
		$order_number = ltrim( sanitize_text_field( $order_number ), '#' );
		if ( '' === $order_number || strlen( $order_number ) > self::MAX_ORDER_NUMBER_LENGTH ) {
			return 0;
		}

		/** This filter is documented in WooCommerce: includes/shortcodes/class-wc-shortcode-order-tracking.php */
		return absint( apply_filters( 'woocommerce_shortcode_order_tracking_order_id', $order_number ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own order-tracking filter, applied on purpose so order number plugins work.
	}

	/**
	 * Normalised email, or empty when it cannot be an email.
	 *
	 * Validated without any WordPress function that has a filter
	 * (sanitize_text_field(), sanitize_email() and is_email() all pass the
	 * address to one), so no hook sees what a visitor typed (M5 review). The
	 * value is only ever compared as an HMAC, so validation only has to be
	 * strict, not repairing: printable ASCII without spaces and exactly one
	 * "@" — WooCommerce accepts billing emails through is_email(), which allows
	 * nothing else, so no real billing email is refused.
	 *
	 * @param string $email Email as entered.
	 */
	private static function clean_email( string $email ): string {
		$email = EmailHasher::normalise( $email );

		if ( strlen( $email ) > self::MAX_EMAIL_LENGTH || 1 !== preg_match( '/^[\x21-\x3F\x41-\x7E]+@[\x21-\x3F\x41-\x7E]+\z/', $email ) ) {
			return '';
		}

		return $email;
	}
}
