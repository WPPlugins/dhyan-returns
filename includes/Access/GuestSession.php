<?php
/**
 * A verified guest session.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Access;

use DateTimeImmutable;
use DateTimeZone;
use DhyanSoftware\Returns\Domain\RowFormat;
use DhyanSoftware\Returns\Persistence\TokenRepository;

defined( 'ABSPATH' ) || exit;

/**
 * A guest session row that was valid (unused, unexpired) when it was read.
 *
 * The cookie holds an opaque random ID; the row (stored by its SHA-256, purpose
 * `guest_session`) binds it to one order ID and the HMAC of that order's
 * billing email. Lifetime is fixed at 30 minutes from the moment the guest
 * proved ownership; it does not slide. `Ownership` decides access and checks
 * the order ID, the email binding and the expiry again.
 */
final class GuestSession {

	public const LIFETIME = 1800;

	/**
	 * Token row ID.
	 *
	 * @var int
	 */
	private int $token_id;

	/**
	 * Order the session is bound to.
	 *
	 * @var int
	 */
	private int $order_id;

	/**
	 * HMAC of the billing email at the time ownership was proven.
	 *
	 * @var string
	 */
	private string $email_hash;

	/**
	 * Expiry (UTC).
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $expires_at;

	/**
	 * Constructor.
	 *
	 * @param int               $token_id   Token row ID.
	 * @param int               $order_id   Order ID.
	 * @param string            $email_hash Email HMAC.
	 * @param DateTimeImmutable $expires_at Expiry.
	 * @throws \InvalidArgumentException When an ID is not positive.
	 */
	public function __construct( int $token_id, int $order_id, string $email_hash, DateTimeImmutable $expires_at ) {
		if ( $token_id < 1 || $order_id < 1 ) {
			throw new \InvalidArgumentException( 'IDs must be positive.' );
		}

		$this->token_id   = $token_id;
		$this->order_id   = $order_id;
		$this->email_hash = $email_hash;
		$this->expires_at = $expires_at->setTimezone( new DateTimeZone( 'UTC' ) );
	}

	/**
	 * The session of the current request, from the session cookie.
	 *
	 * Null when there is no cookie, it is malformed, or its row is unknown,
	 * used (revoked) or expired.
	 *
	 * @param SessionCookie|null   $cookie Cookie reader.
	 * @param TokenRepository|null $tokens Token storage.
	 */
	public static function current( ?SessionCookie $cookie = null, ?TokenRepository $tokens = null ): ?self {
		$cookie = $cookie ?? new WordPressSessionCookie();
		$raw    = $cookie->read();
		if ( null === $raw ) {
			return null;
		}

		return self::from_raw( $raw, $tokens ?? new TokenRepository() );
	}

	/**
	 * The valid session for a raw session ID.
	 *
	 * @param string          $raw    Raw session ID.
	 * @param TokenRepository $tokens Token storage.
	 */
	public static function from_raw( string $raw, TokenRepository $tokens ): ?self {
		if ( ! Token::is_valid( $raw ) ) {
			return null;
		}

		$row = $tokens->find_valid_by_hash( Token::hash( $raw ), TokenRepository::PURPOSE_GUEST_SESSION );
		if ( null === $row || $row['order_id'] < 1 ) {
			return null;
		}

		try {
			$expires_at = RowFormat::parse_datetime( $row['expires_at'] );
		} catch ( \InvalidArgumentException $e ) {
			return null;
		}

		return new self( $row['id'], $row['order_id'], $row['email_hash'], $expires_at );
	}

	/**
	 * Token row ID (used to revoke the session).
	 */
	public function get_token_id(): int {
		return $this->token_id;
	}

	/**
	 * Order the session is bound to.
	 */
	public function get_order_id(): int {
		return $this->order_id;
	}

	/**
	 * HMAC of the billing email the session was started with.
	 */
	public function get_email_hash(): string {
		return $this->email_hash;
	}

	/**
	 * Expiry (UTC).
	 */
	public function get_expires_at(): DateTimeImmutable {
		return $this->expires_at;
	}

	/**
	 * Whether the session has expired at a moment.
	 *
	 * @param DateTimeImmutable $now Moment.
	 */
	public function is_expired_at( DateTimeImmutable $now ): bool {
		return $this->expires_at <= $now;
	}
}
