<?php
/**
 * Suggested privacy-policy text.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Privacy;

use DhyanSoftware\Returns\Admin\ActionRefill;
use DhyanSoftware\Returns\Access\GuestAccess;
use DhyanSoftware\Returns\Access\GuestSession;
use DhyanSoftware\Returns\Access\RateLimiter;
use DhyanSoftware\Returns\Access\SessionCookie;
use DhyanSoftware\Returns\Portal\FormRefill;

defined( 'ABSPATH' ) || exit;

/**
 * Text for Settings → Privacy → Policy Guide (wp_add_privacy_policy_content()).
 *
 * A suggestion the merchant adapts: it says what the plugin stores and does,
 * "helps you" wording, no compliance claim (planning doc 10 §10; flagged for
 * the legal review O-10). Plain HTML paragraphs; lifetimes and the cookie
 * name come from the classes that use them.
 */
final class PolicyText {

	/**
	 * Hooked to `admin_init`: add the text to WordPress's Policy Guide.
	 */
	public static function register(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		wp_add_privacy_policy_content( self::title(), wp_kses_post( self::html() ) );
	}

	/**
	 * Name shown in the Policy Guide.
	 */
	public static function title(): string {
		return 'Dhyan Returns & Exchanges for WooCommerce';
	}

	/**
	 * The suggested text: one paragraph per topic.
	 */
	public static function html(): string {
		$html = '';
		foreach ( self::paragraphs() as $paragraph ) {
			$html .= '<p>' . $paragraph . '</p>' . "\n";
		}

		return $html;
	}

	/**
	 * The paragraphs (topic => text; texts hold no markup).
	 *
	 * @return array<string, string>
	 */
	public static function paragraphs(): array {
		return array(
			'intro'     => __( 'Suggested text: this store uses Dhyan Returns & Exchanges for WooCommerce to handle return, exchange and refund requests. Adapt this text to your store and have it checked; the plugin helps you handle returns, it does not make your store compliant with any law.', 'dhyan-returns' ),
			'stored'    => __( 'When you ask for a return, we store the order it belongs to, your email address, your customer account (if you have one), the items and quantities you want to return, the reasons and comments you give, the outcome you choose (refund, exchange or store credit), messages about the request and its status history (for example when it was approved, received or refunded).', 'dhyan-returns' ),
			'who'       => __( 'This information is stored on this website only. You can see your own requests in your account or through a guest link; our staff who manage the shop can see all requests. Refunds and store credit are made through WooCommerce and are kept with your order.', 'dhyan-returns' ),
			'guest'     => sprintf(
				/* translators: 1: link lifetime in minutes, 2: cookie name, 3: guest session lifetime in minutes. */
				__( 'If you do not have an account, we email a one-time access link to the billing email address of the order. The link is valid for %1$d minutes and only a hash of it is stored. After you use it, a cookie named "%2$s" keeps you signed in to that one order for %3$d minutes; it holds a random identifier, not your order number or email address. Links in the order completion email are valid until the end of the return period.', 'dhyan-returns' ),
				(int) ( GuestAccess::ACCESS_LIFETIME / 60 ),
				SessionCookie::NAME,
				(int) ( GuestSession::LIFETIME / 60 )
			),
			'refill'    => sprintf(
				/* translators: %d: minutes. */
				__( 'If the return form shows an error, the items, reasons and comments you entered are kept for %d minutes so that you do not have to type them again, then deleted.', 'dhyan-returns' ),
				(int) ( FormRefill::TTL / 60 )
			) . ' ' . sprintf(
				/* translators: %d: minutes. */
				__( 'Likewise, when a shop manager\'s action on your request is refused, the message, reason or amounts they entered are kept for %d minutes, for that shop manager only, then deleted.', 'dhyan-returns' ),
				(int) ( ActionRefill::TTL / 60 )
			),
			'emails'    => __( 'We send you emails about your request: when it is received, approved, rejected, refunded, credited, completed or cancelled, and the guest access link when you ask for one. The shop staff receive an email about each new request.', 'dhyan-returns' ),
			'limits'    => sprintf(
				/* translators: 1: minutes, 2: minutes. */
				__( 'To protect the guest lookup against misuse we count attempts per email address and order, per IP address and per email address. The counters are stored under keyed hashes, not the email or IP address itself, and expire after %1$d to %2$d minutes.', 'dhyan-returns' ),
				(int) ( RateLimiter::WINDOW / 60 ),
				(int) ( RateLimiter::LINK_WINDOW / 60 )
			),
			'retention' => __( 'Return requests are kept until the store deletes them, because they belong to the order and refund records. The store can choose to anonymise closed requests automatically after a number of days. When you ask us to erase your personal data, your email address, the link to your account and the comments and messages you wrote in closed requests are anonymised; open requests are kept until they are closed.', 'dhyan-returns' ),
			'external'  => __( 'The plugin sends no data to any outside service.', 'dhyan-returns' ),
			'uninstall' => __( 'If the store removes the plugin and has chosen to delete its data, the return requests, their history, the access links, the counters and the plugin settings are deleted. WooCommerce orders, refunds, order notes, customer accounts and store credit coupons are not deleted by the plugin.', 'dhyan-returns' ),
		);
	}
}
