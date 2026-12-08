<?php
/**
 * Random public identifiers for requests.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * 26-character Crockford base32 identifiers used in URLs instead of row IDs.
 *
 * Each character carries 5 random bits (130 bits in total), so identifiers are
 * unguessable and never sequential. Crockford's alphabet leaves out I, L, O
 * and U to avoid misreading.
 */
final class PublicId {

	public const LENGTH = 26;

	private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

	/**
	 * Generate a new identifier.
	 */
	public static function generate(): string {
		$bytes = random_bytes( self::LENGTH );
		$id    = '';

		for ( $i = 0; $i < self::LENGTH; $i++ ) {
			// 256 is a multiple of 32, so masking the low 5 bits keeps every character equally likely.
			$id .= self::ALPHABET[ ord( $bytes[ $i ] ) & 31 ];
		}

		return $id;
	}

	/**
	 * Whether a string has the shape of a public identifier.
	 *
	 * @param string $id Identifier to check.
	 */
	public static function is_valid( string $id ): bool {
		return 1 === preg_match( '/^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}\z/', $id );
	}
}
