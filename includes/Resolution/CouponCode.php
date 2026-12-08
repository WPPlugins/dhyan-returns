<?php
/**
 * Store credit coupon codes.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Resolution;

use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * The coupon code of a request's store credit: "rc-" followed by 24
 * lowercase hex characters (96 bits) of
 * HMAC-SHA256( request public ID, HMAC-SHA256( "dhyan_returns_store_credit", site secret ) ).
 *
 * Unguessable without the per-site secret, and the same for the same request,
 * so a retry finds the coupon it created before instead of creating a second
 * one. The derived key keeps coupon codes apart from every other use of the
 * secret (email hashes, rate-limit keys).
 *
 * Plain PHP (no WordPress calls).
 */
final class CouponCode {

	public const PREFIX = 'rc-';

	public const LENGTH = 24;

	/**
	 * The code of a request's store credit.
	 *
	 * @param string $public_id Request public ID.
	 * @param string $secret    Per-site secret (Access\SiteSecret).
	 * @throws InvalidArgumentException When the public ID or the secret is empty.
	 */
	public static function for_request( string $public_id, string $secret ): string {
		if ( '' === $public_id || '' === $secret ) {
			throw new InvalidArgumentException( 'Public ID and secret are required.' );
		}

		$key = hash_hmac( 'sha256', 'dhyan_returns_store_credit', $secret );

		return self::PREFIX . substr( hash_hmac( 'sha256', $public_id, $key ), 0, self::LENGTH );
	}

	/**
	 * Whether a string has the format of a store credit code.
	 *
	 * @param string $code Code.
	 */
	public static function is_valid( string $code ): bool {
		return 1 === preg_match( '/^rc-[0-9a-f]{' . self::LENGTH . '}\z/', $code );
	}
}
