<?php
/**
 * Who performs an action on a request.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Actor types recorded on every request event.
 */
final class Actor {

	/** The customer who owns the request (logged in or verified guest). */
	public const CUSTOMER = 'customer';

	/** A user with the shop-management capability. */
	public const MERCHANT = 'merchant';

	/** The plugin itself (scheduled jobs, automation added by extensions). */
	public const SYSTEM = 'system';

	/**
	 * All actor types.
	 *
	 * @return string[]
	 */
	public static function all(): array {
		return array( self::CUSTOMER, self::MERCHANT, self::SYSTEM );
	}

	/**
	 * Whether a string is a known actor type.
	 *
	 * @param string $actor Actor to check.
	 */
	public static function is_valid( string $actor ): bool {
		return in_array( $actor, self::all(), true );
	}
}
