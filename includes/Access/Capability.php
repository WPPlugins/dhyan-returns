<?php
/**
 * The merchant capability.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Access;

defined( 'ABSPATH' ) || exit;

/**
 * Who may manage returns (security strategy §2): `manage_woocommerce` by
 * default (shop managers and administrators). Stores can map a custom
 * capability with the `dhyan_returns_capability` filter.
 *
 * The M3 settings tab is unaffected: WooCommerce enforces
 * `manage_woocommerce` on its own settings screens.
 */
final class Capability {

	public const DEFAULT = 'manage_woocommerce';

	/**
	 * The capability that manages returns.
	 */
	public static function manage(): string {
		/**
		 * Filters the capability needed to view and manage all returns.
		 *
		 * A non-string or empty value falls back to `manage_woocommerce`.
		 *
		 * @since 1.0.0
		 *
		 * @param string $capability Capability name.
		 */
		return self::from_filtered( apply_filters( 'dhyan_returns_capability', self::DEFAULT ) );
	}

	/**
	 * Whether the current user may manage returns.
	 */
	public static function current_user_can_manage(): bool {
		// phpcs:ignore WordPress.WP.Capabilities.Undetermined -- manage_woocommerce unless a store maps its own capability with the documented filter.
		return current_user_can( self::manage() );
	}

	/**
	 * The filtered value if it is a usable capability name, else the default.
	 *
	 * @param mixed $value Value returned by the filter (a callback may return anything).
	 */
	public static function from_filtered( $value ): string {
		if ( ! is_string( $value ) ) {
			return self::DEFAULT;
		}

		$value = trim( $value );

		return '' === $value ? self::DEFAULT : $value;
	}
}
