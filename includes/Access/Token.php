<?php
/**
 * Raw token format and hashing.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Access;

defined( 'ABSPATH' ) || exit;

/**
 * Raw tokens (guest access links, start-a-return links, guest session IDs).
 *
 * A raw token is 32 random bytes written with the URL-safe alphabet of
 * RFC 4648 §5 (base64url) without padding: 43 characters from
 * `A-Z a-z 0-9 - _`. Only `hash()` of it is stored. A raw token is returned
 * to the caller once and is never stored, logged, cached, put in an option
 * or transient, or passed to one of the plugin's own hooks. Where it is sent
 * (an email link, the session cookie) it is escaped or sanitized like any
 * other value, so WordPress's own escaping and sanitizing filters see it as
 * part of that link or cookie.
 */
final class Token {

	public const BYTES = 32;

	/** The URL-safe alphabet of RFC 4648 §5, in order (index = 6-bit value). */
	private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';

	/**
	 * A new raw token.
	 *
	 * @param RandomSource $random Random source.
	 * @throws \UnexpectedValueException When the random source returns the wrong number of bytes.
	 */
	public static function generate( RandomSource $random ): string {
		$bytes = $random->bytes( self::BYTES );
		if ( self::BYTES !== strlen( $bytes ) ) {
			throw new \UnexpectedValueException( 'Random source returned the wrong number of bytes.' );
		}

		return self::encode( $bytes );
	}

	/**
	 * The bytes as URL-safe characters (RFC 4648 §5 alphabet, no padding):
	 * every 6 bits become one character, the last group is filled with zero
	 * bits. 32 bytes give 43 characters.
	 *
	 * @param string $bytes Binary string.
	 */
	public static function encode( string $bytes ): string {
		$out    = '';
		$buffer = 0;
		$bits   = 0;
		$length = strlen( $bytes );

		for ( $i = 0; $i < $length; $i++ ) {
			$buffer = ( ( $buffer << 8 ) | ord( $bytes[ $i ] ) ) & 0xFFFF;
			$bits  += 8;
			while ( $bits >= 6 ) {
				$bits -= 6;
				$out  .= self::ALPHABET[ ( $buffer >> $bits ) & 0x3F ];
			}
		}

		if ( $bits > 0 ) {
			$out .= self::ALPHABET[ ( $buffer << ( 6 - $bits ) ) & 0x3F ];
		}

		return $out;
	}

	/**
	 * Whether a value has the raw token format. Checked before any lookup.
	 *
	 * @param string $raw Value from a URL or cookie.
	 */
	public static function is_valid( string $raw ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9_-]{43}\z/', $raw );
	}

	/**
	 * The stored form of a raw token: SHA-256, 64 lowercase hex characters.
	 *
	 * A plain hash is enough because the token itself has 256 random bits.
	 *
	 * @param string $raw Raw token.
	 */
	public static function hash( string $raw ): string {
		return hash( 'sha256', $raw );
	}
}
