<?php
/**
 * The client IP used for the per-IP rate limit.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Access;

defined( 'ABSPATH' ) || exit;

/**
 * REMOTE_ADDR, nothing else by default.
 *
 * Behind a CDN or proxy REMOTE_ADDR is the proxy, so the per-IP limit is only
 * the second line of defence (the email+order limit comes first). Headers such
 * as X-Forwarded-For can be set by the client unless a trusted proxy rewrites
 * them, so none is read here; a store that trusts its proxy returns the right
 * address from the `dhyan_returns_client_ip` filter.
 */
final class ClientIp {

	/**
	 * The client IP, or an empty string when there is no valid one (the IP
	 * bucket is then skipped).
	 */
	public static function get(): string {
		// Sanitized when read, then accepted only if it is a valid IPv4 or IPv6 address.
		$remote_addr = isset( $_SERVER['REMOTE_ADDR'] ) ? self::validate( sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) ) : '';

		/**
		 * Filters the client IP used to rate-limit guest order lookups.
		 *
		 * Return the visitor's address when the store sits behind a proxy it
		 * trusts (for example from a header that proxy sets). A value that is
		 * not a valid IP is ignored and REMOTE_ADDR is used. The IP is used only
		 * for rate limiting and is never stored: the counter key is a keyed hash.
		 *
		 * @since 1.0.0
		 *
		 * @param string $ip          IP to use (REMOTE_ADDR, or empty when it is not a valid IP).
		 * @param string $remote_addr REMOTE_ADDR (empty when it is not a valid IP).
		 */
		$filtered = apply_filters( 'dhyan_returns_client_ip', $remote_addr, $remote_addr );

		return self::pick( $remote_addr, $filtered );
	}

	/**
	 * A valid IPv4 or IPv6 address, or an empty string.
	 *
	 * @param mixed $value Candidate.
	 */
	public static function validate( $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}

		$ip = filter_var( trim( $value ), FILTER_VALIDATE_IP );

		return is_string( $ip ) ? $ip : '';
	}

	/**
	 * The filtered IP when it is valid, otherwise REMOTE_ADDR.
	 *
	 * @param string $remote_addr REMOTE_ADDR (validated again here) or empty.
	 * @param mixed  $filtered    Value returned by the filter.
	 */
	public static function pick( string $remote_addr, $filtered ): string {
		$ip = self::validate( $filtered );

		return '' !== $ip ? $ip : self::validate( $remote_addr );
	}
}
