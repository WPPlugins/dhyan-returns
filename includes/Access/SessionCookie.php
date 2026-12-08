<?php
/**
 * The guest session cookie.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Access;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the guest session cookie. Only the portal's request
 * handlers (M5) write it; nothing sends a cookie on normal page loads.
 */
interface SessionCookie {

	public const NAME = 'dhyan_returns_session';

	/**
	 * Send the cookie for a new session.
	 *
	 * @param GuestSessionGrant $grant New session.
	 * @return bool False when headers were already sent.
	 */
	public function set( GuestSessionGrant $grant ): bool;

	/**
	 * The raw session ID from the request, if it has the token format.
	 */
	public function read(): ?string;

	/**
	 * Revoke the current session (its row is marked used) and expire the cookie.
	 */
	public function clear(): void;
}
