<?php
/**
 * The guest session cookie, WordPress implementation.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Access;

use DhyanSoftware\Returns\Persistence\TokenRepository;

defined( 'ABSPATH' ) || exit;

/**
 * `dhyan_returns_session`: HttpOnly, SameSite=Lax, Secure on HTTPS, WordPress
 * cookie path and domain. The value is the opaque session ID only.
 */
final class WordPressSessionCookie implements SessionCookie {

	/**
	 * Token storage (to revoke the session on clear()).
	 *
	 * @var TokenRepository
	 */
	private TokenRepository $tokens;

	/**
	 * Constructor.
	 *
	 * @param TokenRepository|null $tokens Token storage.
	 */
	public function __construct( ?TokenRepository $tokens = null ) {
		$this->tokens = $tokens ?? new TokenRepository();
	}

	/**
	 * Send the cookie for a new session.
	 *
	 * @param GuestSessionGrant $grant New session.
	 */
	public function set( GuestSessionGrant $grant ): bool {
		if ( headers_sent() ) {
			return false;
		}

		$sent = setcookie( self::NAME, $grant->get_token(), self::options( $grant->get_expires_at()->getTimestamp() ) );
		if ( $sent ) {
			$_COOKIE[ self::NAME ] = $grant->get_token();
		}

		return $sent;
	}

	/**
	 * The raw session ID from the request, if it has the token format.
	 */
	public function read(): ?string {
		if ( ! isset( $_COOKIE[ self::NAME ] ) || ! is_string( $_COOKIE[ self::NAME ] ) ) {
			return null;
		}

		// Sanitized when read, then accepted only in the strict token format (43 characters of [A-Za-z0-9_-]).
		$value = sanitize_text_field( wp_unslash( $_COOKIE[ self::NAME ] ) );

		return Token::is_valid( $value ) ? $value : null;
	}

	/**
	 * Revoke the current session and expire the cookie.
	 */
	public function clear(): void {
		$raw = $this->read();
		if ( null !== $raw ) {
			$session = GuestSession::from_raw( $raw, $this->tokens );
			if ( null !== $session ) {
				$this->tokens->mark_used( $session->get_token_id() );
			}
		}

		unset( $_COOKIE[ self::NAME ] );

		if ( ! headers_sent() ) {
			setcookie( self::NAME, '', self::options( 1 ) );
		}
	}

	/**
	 * Cookie attributes.
	 *
	 * @param int $expires Unix time.
	 * @return array{expires: int, path: string, domain: string, secure: bool, httponly: bool, samesite: string}
	 */
	private static function options( int $expires ): array {
		return array(
			'expires'  => $expires,
			'path'     => COOKIEPATH ? COOKIEPATH : '/',
			'domain'   => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
			'secure'   => is_ssl(),
			'httponly' => true,
			'samesite' => 'Lax',
		);
	}
}
