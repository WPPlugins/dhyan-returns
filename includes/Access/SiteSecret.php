<?php
/**
 * The per-site secret stored in a WordPress option.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Access;

defined( 'ABSPATH' ) || exit;

/**
 * Reads, and on first use creates, the option `dhyan_returns_secret`.
 *
 * The option is not autoloaded and is never part of the settings array, so it
 * costs no query on pages that do not use the Access layer. Its value is never
 * output, logged, exported or passed to a hook. It is regenerated only when it
 * is missing or malformed (which makes existing tokens and email hashes stop
 * matching: customers simply ask for a new link).
 */
final class SiteSecret implements SecretProvider {

	public const OPTION = 'dhyan_returns_secret';

	/**
	 * Random source for a new secret.
	 *
	 * @var RandomSource
	 */
	private RandomSource $random;

	/**
	 * Secret read during this request.
	 *
	 * @var string|null
	 */
	private ?string $secret = null;

	/**
	 * Constructor. Does not read the option.
	 *
	 * @param RandomSource|null $random Random source.
	 */
	public function __construct( ?RandomSource $random = null ) {
		$this->random = $random ?? new SystemRandom();
	}

	/**
	 * The secret, created on first use.
	 */
	public function get(): string {
		if ( null !== $this->secret ) {
			return $this->secret;
		}

		$stored = get_option( self::OPTION, false );
		if ( is_string( $stored ) && self::is_valid( $stored ) ) {
			$this->secret = $stored;
			return $stored;
		}

		$secret = bin2hex( $this->random->bytes( 32 ) );

		if ( false === $stored ) {
			// Option missing: create it, not autoloaded.
			$created = add_option( self::OPTION, $secret, '', false );
			if ( ! $created ) {
				// Another request created it first; use that value if it is valid.
				wp_cache_delete( self::OPTION, 'options' );
				wp_cache_delete( 'notoptions', 'options' );
				$stored = get_option( self::OPTION, false );
				if ( is_string( $stored ) && self::is_valid( $stored ) ) {
					$this->secret = $stored;
					return $stored;
				}
				update_option( self::OPTION, $secret, false );
			}
		} else {
			// Present but malformed: replace it.
			update_option( self::OPTION, $secret, false );
		}

		$this->secret = $secret;

		return $secret;
	}

	/**
	 * Whether a value is a well-formed secret (64 lowercase hex characters).
	 *
	 * @param string $value Value.
	 */
	public static function is_valid( string $value ): bool {
		return 1 === preg_match( '/^[0-9a-f]{64}\z/', $value );
	}
}
