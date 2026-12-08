<?php
/**
 * Rate limits for guest order lookups.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Access;

defined( 'ABSPATH' ) || exit;

/**
 * Fixed-window counters (security strategy §1 and §3).
 *
 * Three buckets:
 * - email + order: 5 attempts per 15 minutes (the main control: it stops
 *   guessing order numbers for one email, or emails for one order);
 * - IP: 30 attempts per 15 minutes (second line only: many customers can share
 *   an IP behind CGNAT or a proxy, and REMOTE_ADDR may be the proxy);
 * - email: at most 3 access links issued per hour (counted only when a link is
 *   issued; protects a victim's inbox from being flooded).
 *
 * Every key is an HMAC (with a key derived from the per-site secret) of the
 * bucket name, window and value, cut to 32 hex characters: no email, order
 * number or IP appears in any key or value. IPv6 addresses count per /64,
 * because one visitor usually controls a whole /64.
 */
final class RateLimiter {

	public const WINDOW            = 900;
	public const EMAIL_ORDER_LIMIT = 5;
	public const IP_LIMIT          = 30;
	public const LINK_WINDOW       = 3600;
	public const LINKS_PER_EMAIL   = 3;

	/**
	 * Counter storage.
	 *
	 * @var CounterStore
	 */
	private CounterStore $store;

	/**
	 * Per-site secret.
	 *
	 * @var SecretProvider
	 */
	private SecretProvider $secret;

	/**
	 * Clock.
	 *
	 * @var Clock
	 */
	private Clock $clock;

	/**
	 * Constructor. Reads nothing.
	 *
	 * @param CounterStore|null   $store  Counter storage.
	 * @param SecretProvider|null $secret Per-site secret.
	 * @param Clock|null          $clock  Clock.
	 */
	public function __construct( ?CounterStore $store = null, ?SecretProvider $secret = null, ?Clock $clock = null ) {
		$this->store  = $store ?? new TransientCounterStore();
		$this->secret = $secret ?? new SiteSecret();
		$this->clock  = $clock ?? new SystemClock();
	}

	/**
	 * Count one lookup attempt in the email+order and IP buckets.
	 *
	 * Every attempt counts, whether it matches or not.
	 *
	 * @param string $email    Email as entered (normalised here).
	 * @param int    $order_id Order ID the number resolved to (0 when it resolved to nothing).
	 * @param string $ip       Client IP, or empty to skip the IP bucket.
	 * @return bool False when any bucket is over its limit.
	 */
	public function attempt( string $email, int $order_id, string $ip ): bool {
		$allowed = $this->hit( 'email_order', EmailHasher::normalise( $email ) . '|' . max( 0, $order_id ), self::WINDOW ) <= self::EMAIL_ORDER_LIMIT;

		$ip_value = self::ip_value( $ip );
		if ( '' !== $ip_value ) {
			$allowed = $this->hit( 'ip', $ip_value, self::WINDOW ) <= self::IP_LIMIT && $allowed;
		}

		return $allowed;
	}

	/**
	 * Whether another access link may be sent to this email in the current hour.
	 *
	 * @param string $email Email (normalised here).
	 */
	public function can_issue_link( string $email ): bool {
		return $this->store->get( $this->key( 'links', EmailHasher::normalise( $email ), self::LINK_WINDOW ) ) < self::LINKS_PER_EMAIL;
	}

	/**
	 * Count one issued access link for this email.
	 *
	 * @param string $email Email (normalised here).
	 */
	public function record_link( string $email ): void {
		$this->hit( 'links', EmailHasher::normalise( $email ), self::LINK_WINDOW );
	}

	/**
	 * Add one to a bucket of the current window.
	 *
	 * @param string $bucket Bucket name.
	 * @param string $value  Value the bucket is for.
	 * @param int    $window Window length in seconds.
	 * @return int New count.
	 */
	private function hit( string $bucket, string $value, int $window ): int {
		$now  = $this->clock->now()->getTimestamp();
		$ends = ( intdiv( $now, $window ) + 1 ) * $window;

		return $this->store->increment( $this->key( $bucket, $value, $window ), $ends - $now );
	}

	/**
	 * Hashed key of a bucket in the current window.
	 *
	 * @param string $bucket Bucket name.
	 * @param string $value  Value the bucket is for.
	 * @param int    $window Window length in seconds.
	 */
	private function key( string $bucket, string $value, int $window ): string {
		$index = intdiv( $this->clock->now()->getTimestamp(), $window );
		$key   = hash_hmac( 'sha256', 'dhyan_returns_rate_limit', $this->secret->get() );

		return substr( hash_hmac( 'sha256', $bucket . '|' . $window . '|' . $index . '|' . $value, $key ), 0, 32 );
	}

	/**
	 * The value an IP is counted under: the address itself for IPv4, the /64
	 * prefix for IPv6; empty when the IP is not valid.
	 *
	 * @param string $ip Client IP.
	 */
	public static function ip_value( string $ip ): string {
		$ip = ClientIp::validate( $ip );
		if ( '' === $ip ) {
			return '';
		}

		$packed = inet_pton( $ip );
		if ( false === $packed ) {
			return '';
		}
		if ( 16 === strlen( $packed ) ) {
			// Mapped IPv4 (::ffff:a.b.c.d) counts as the IPv4 address.
			if ( str_repeat( "\0", 10 ) . "\xff\xff" === substr( $packed, 0, 12 ) ) {
				return (string) inet_ntop( substr( $packed, 12 ) );
			}

			return (string) inet_ntop( substr( $packed, 0, 8 ) . str_repeat( "\0", 8 ) ) . '/64';
		}

		return (string) inet_ntop( $packed );
	}
}
