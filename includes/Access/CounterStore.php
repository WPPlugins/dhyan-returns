<?php
/**
 * Storage for rate-limit counters.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Access;

defined( 'ABSPATH' ) || exit;

/**
 * Integer counters that expire. Keys are already hashed by RateLimiter
 * (32 lowercase hex characters), so a store never sees an email, order number
 * or IP.
 */
interface CounterStore {

	/**
	 * Current value (0 when missing or expired).
	 *
	 * @param string $key Hashed key.
	 */
	public function get( string $key ): int;

	/**
	 * Add one and return the new value.
	 *
	 * @param string $key Hashed key.
	 * @param int    $ttl Seconds until the counter expires (at least 1).
	 */
	public function increment( string $key, int $ttl ): int;
}
