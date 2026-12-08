<?php
/**
 * Keeps page caches away from the pages that show a customer's own data.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Portal;

defined( 'ABSPATH' ) || exit;

/**
 * Marks one response as personal, so no page cache, proxy or browser keeps a
 * copy (M5, completed in M18 part 2 for caching plugins):
 *
 * - The constants `DONOTCACHEPAGE`, `DONOTCACHEOBJECT` and `DONOTCACHEDB`,
 *   the same three WooCommerce defines for the cart, checkout and My Account
 *   pages (`WC_Cache_Helper::set_nocache_constants()`). WP Super Cache, W3 Total
 *   Cache, LiteSpeed Cache and WP Rocket read `DONOTCACHEPAGE`; W3 Total Cache
 *   also reads the other two.
 * - WordPress's `nocache_headers()`, with `no-store` and `private` added to its
 *   `Cache-Control` value. WordPress 6.6 sends them only to logged-in visitors,
 *   and a guest's lookup or session page is personal too. Varnish, Cloudflare
 *   (APO included) and other proxies decide by this header alone.
 *
 * Used only where the response is personal: the My Account returns endpoint,
 * a page holding the portal shortcode or block, the portal's form handlers.
 * Never site-wide: nothing here is hooked on its own.
 */
final class NoCache {

	/**
	 * Constants read by page-cache plugins, in the order WooCommerce defines them.
	 */
	public const CONSTANTS = array( 'DONOTCACHEPAGE', 'DONOTCACHEOBJECT', 'DONOTCACHEDB' );

	/**
	 * Directives every personal response carries.
	 */
	public const DIRECTIVES = array( 'no-cache', 'must-revalidate', 'max-age=0', 'no-store', 'private' );

	/**
	 * Mark this response as personal: constants and, when output has not
	 * started, the headers.
	 */
	public static function apply(): void {
		self::define_constants();
		self::send_headers();
	}

	/**
	 * Define the constants that are not defined yet (another plugin or
	 * WooCommerce may have defined them first).
	 */
	public static function define_constants(): void {
		foreach ( self::CONSTANTS as $name ) {
			if ( ! defined( $name ) ) {
				define( $name, true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.VariableConstantNameFound -- The shared constants page-cache plugins read (WP Super Cache, W3 Total Cache, LiteSpeed Cache, WP Rocket); names from CONSTANTS only.
			}
		}
	}

	/**
	 * WordPress's no-cache headers with the stricter `Cache-Control`, unless
	 * output has started.
	 */
	public static function send_headers(): void {
		if ( headers_sent() ) {
			return;
		}

		nocache_headers();
		$headers = wp_get_nocache_headers();
		header( 'Cache-Control: ' . self::cache_control( is_string( $headers['Cache-Control'] ?? null ) ? $headers['Cache-Control'] : '' ) );
	}

	/**
	 * The `Cache-Control` value: the given directives (as WordPress or a filter
	 * made them), then every one of DIRECTIVES that is missing. A `public` or
	 * `max-age` / `s-maxage` other than 0 is dropped, since it would allow
	 * storing.
	 *
	 * @param string $current Current value, for example WordPress's no-cache value.
	 */
	public static function cache_control( string $current ): string {
		$kept = array();
		foreach ( explode( ',', $current ) as $directive ) {
			$directive = strtolower( trim( $directive ) );
			if ( '' === $directive || in_array( $directive, $kept, true ) || ! self::keeps( $directive ) ) {
				continue;
			}
			$kept[] = $directive;
		}

		foreach ( self::DIRECTIVES as $directive ) {
			if ( ! in_array( $directive, $kept, true ) ) {
				$kept[] = $directive;
			}
		}

		return implode( ', ', $kept );
	}

	/**
	 * Whether a directive may stay on a personal response.
	 *
	 * @param string $directive Lower-case directive.
	 */
	private static function keeps( string $directive ): bool {
		if ( 'public' === $directive || 'immutable' === $directive ) {
			return false;
		}

		if ( 1 === preg_match( '/^(?:s-maxage|max-age|stale-while-revalidate|stale-if-error)\s*=\s*"?(\d+)"?$/', $directive, $match ) ) {
			return 'max-age' === substr( $directive, 0, 7 ) && 0 === (int) $match[1];
		}

		return true;
	}
}
