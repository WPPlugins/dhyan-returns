<?php
/**
 * Keyed hashes of email addresses.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Access;

defined( 'ABSPATH' ) || exit;

/**
 * Email addresses are stored and compared only as HMAC-SHA256 with the
 * per-site secret, so a leaked tokens table does not reveal them and cannot
 * be checked against a list of known addresses without the secret.
 */
final class EmailHasher {

	/**
	 * Per-site secret.
	 *
	 * @var SecretProvider
	 */
	private SecretProvider $secret;

	/**
	 * Constructor. Does not read the secret.
	 *
	 * @param SecretProvider|null $secret Per-site secret.
	 */
	public function __construct( ?SecretProvider $secret = null ) {
		$this->secret = $secret ?? new SiteSecret();
	}

	/**
	 * Normalised form of an email: surrounding whitespace removed, lowercase.
	 *
	 * @param string $email Email address.
	 */
	public static function normalise( string $email ): string {
		return strtolower( trim( $email ) );
	}

	/**
	 * HMAC-SHA256 of the normalised email, 64 lowercase hex characters.
	 *
	 * Always computed, also for an empty string, so callers do the same work
	 * whether or not an order exists.
	 *
	 * @param string $email Email address (normalised here).
	 */
	public function hash( string $email ): string {
		return hash_hmac( 'sha256', self::normalise( $email ), $this->secret->get() );
	}

	/**
	 * Constant-time comparison of two hashes. Empty values never match.
	 *
	 * @param string $known Hash from storage or from the order.
	 * @param string $given Hash computed from input.
	 */
	public static function equals( string $known, string $given ): bool {
		if ( '' === $known || '' === $given ) {
			return false;
		}

		return hash_equals( $known, $given );
	}
}
