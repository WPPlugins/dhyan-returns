<?php
/**
 * How a request is settled.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Resolutions a customer may ask for and a merchant may apply.
 *
 * Money moves only through WooCommerce (a WooCommerce
 * refund, or a WooCommerce coupon for store credit) and only on a merchant's
 * click. An exchange is recorded and fulfilled by the merchant by hand.
 */
final class Resolution {

	/** Refund through WooCommerce's refund API. */
	public const REFUND = 'refund';

	/** Replacement or different variant, fulfilled by the merchant. */
	public const EXCHANGE = 'exchange';

	/** Store credit, issued as a single-use WooCommerce coupon. */
	public const STORE_CREDIT = 'store_credit';

	/**
	 * All resolutions.
	 *
	 * @return string[]
	 */
	public static function all(): array {
		return array( self::REFUND, self::EXCHANGE, self::STORE_CREDIT );
	}

	/**
	 * Whether a string is a known resolution.
	 *
	 * @param string $resolution Resolution to check.
	 */
	public static function is_valid( string $resolution ): bool {
		return in_array( $resolution, self::all(), true );
	}
}
