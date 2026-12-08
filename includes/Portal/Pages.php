<?php
/**
 * Where the portal lives: URLs and page detection.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Portal;

use DhyanSoftware\Returns\Settings\SettingsStore;

defined( 'ABSPATH' ) || exit;

/**
 * The My Account `returns` endpoint and the guest page with the
 * `[dhyan_returns_portal]` shortcode or the `dhyan-returns/portal` block (M16).
 * Every redirect target of the handlers is built here from server data (never
 * from a posted URL).
 */
final class Pages {

	public const ENDPOINT    = 'returns';
	public const SHORTCODE   = 'dhyan_returns_portal';
	public const BLOCK       = 'dhyan-returns/portal';
	public const TOKEN_ARG   = 'dhyan_returns_token';
	public const REQUEST_ARG = 'dhyan_returns_request';

	/**
	 * My Account → Returns, optionally with a value (an order ID or a request's public ID).
	 *
	 * @param string $value Endpoint value.
	 */
	public static function account_url( string $value = '' ): string {
		return (string) wc_get_endpoint_url( self::ENDPOINT, $value, (string) wc_get_page_permalink( 'myaccount' ) );
	}

	/**
	 * The guest portal page: the "Returns portal page" setting when it is a
	 * published page, otherwise the page the form was posted from when it is a
	 * published page containing the shortcode or the block, otherwise 0.
	 *
	 * @param int $posted_page_id Page ID posted by the form (checked here).
	 */
	public static function guest_page_id( int $posted_page_id = 0 ): int {
		$page_id = ( new SettingsStore() )->get()->get_portal_page_id();
		if ( $page_id > 0 && self::is_published_page( $page_id ) ) {
			return $page_id;
		}

		if ( $posted_page_id > 0 && self::is_published_page( $posted_page_id ) && self::has_portal( (string) get_post_field( 'post_content', $posted_page_id ) ) ) {
			return $posted_page_id;
		}

		return 0;
	}

	/**
	 * Whether post content holds the portal: the shortcode or the block.
	 *
	 * @param string $content Post content.
	 */
	public static function has_portal( string $content ): bool {
		return has_shortcode( $content, self::SHORTCODE ) || has_block( self::BLOCK, $content );
	}

	/**
	 * URL of the guest portal page; My Account when there is none.
	 *
	 * @param int $posted_page_id Page ID posted by the form (checked).
	 */
	public static function guest_url( int $posted_page_id = 0 ): string {
		$page_id = self::guest_page_id( $posted_page_id );
		$url     = $page_id > 0 ? get_permalink( $page_id ) : false;

		return is_string( $url ) && '' !== $url ? $url : (string) wc_get_page_permalink( 'myaccount' );
	}

	/**
	 * A portal page URL with a raw token as one more query argument (not
	 * escaped: print it with `esc_url()`). The token is 43 characters of
	 * [A-Za-z0-9_-], so it needs no encoding.
	 *
	 * @param string $url   Portal page URL (built on the server).
	 * @param string $token Raw token (or the preview placeholder).
	 */
	public static function with_token( string $url, string $token ): string {
		return add_query_arg( self::TOKEN_ARG, $token, $url );
	}

	/**
	 * The form handler URL.
	 */
	public static function handler_url(): string {
		return admin_url( 'admin-post.php' );
	}

	/**
	 * Whether the current request shows the My Account returns endpoint.
	 */
	public static function is_account_endpoint(): bool {
		return function_exists( 'is_account_page' ) && is_account_page() && is_wc_endpoint_url( self::ENDPOINT );
	}

	/**
	 * Whether the current request is a singular page whose content has the
	 * shortcode or the block. (A block placed in a block-theme template is
	 * covered by the render path itself: Portal::render_portal().)
	 */
	public static function is_guest_page(): bool {
		if ( ! is_singular() ) {
			return false;
		}

		$post = get_queried_object();

		return $post instanceof \WP_Post && self::has_portal( (string) $post->post_content );
	}

	/**
	 * Whether the current request is a portal page (assets, no-cache headers).
	 */
	public static function is_portal_request(): bool {
		return self::is_account_endpoint() || self::is_guest_page();
	}

	/**
	 * Whether a page is published.
	 *
	 * @param int $page_id Page ID.
	 */
	private static function is_published_page( int $page_id ): bool {
		return 'page' === get_post_type( $page_id ) && 'publish' === get_post_status( $page_id );
	}
}
