<?php
/**
 * Rate-limit counters in transients.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Access;

defined( 'ABSPATH' ) || exit;

/**
 * Counters stored as transients named `dhyan_returns_rl_` + the hashed key.
 *
 * Best effort under concurrency: read and write are two steps, so a burst of
 * parallel requests can pass a limit by a few attempts. The limits protect
 * against sustained guessing and inbox flooding, where a few extra attempts
 * do not matter. With a persistent object cache the counters live there.
 */
final class TransientCounterStore implements CounterStore {

	public const PREFIX = 'dhyan_returns_rl_';

	/**
	 * Current value.
	 *
	 * @param string $key Hashed key.
	 */
	public function get( string $key ): int {
		$value = get_transient( self::name( $key ) );

		return is_numeric( $value ) ? max( 0, (int) $value ) : 0;
	}

	/**
	 * Add one and return the new value.
	 *
	 * @param string $key Hashed key.
	 * @param int    $ttl Seconds until the counter expires.
	 */
	public function increment( string $key, int $ttl ): int {
		$count = $this->get( $key ) + 1;
		set_transient( self::name( $key ), $count, max( 1, $ttl ) );

		return $count;
	}

	/**
	 * Transient name for a hashed key.
	 *
	 * @param string $key Hashed key.
	 * @throws \InvalidArgumentException When the key is not 32 lowercase hex characters.
	 */
	private static function name( string $key ): string {
		if ( 1 !== preg_match( '/^[0-9a-f]{32}\z/', $key ) ) {
			throw new \InvalidArgumentException( 'Counter keys must be hashed.' );
		}

		return self::PREFIX . $key;
	}
}
