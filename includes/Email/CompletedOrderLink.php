<?php
/**
 * "Return items from this order" in WooCommerce's Completed-order email.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Email;

use DhyanSoftware\Returns\Access\GuestAccess;
use DhyanSoftware\Returns\Portal\Pages;
use DhyanSoftware\Returns\Settings\SettingsStore;

defined( 'ABSPATH' ) || exit;

/**
 * Adds a start-a-return link (M4 `GuestAccess::issue_start_link()`: valid
 * until the end of the return window, bound to the order and its billing
 * email) after the order table of WooCommerce's "Completed order" email —
 * the only change to a WooCommerce email.
 *
 * Printed only when: the email is `customer_completed_order` and not the
 * admin copy, the setting "Add a 'Return items' link to the Completed order
 * email" is on, a published returns portal page is set, the email goes to
 * exactly the order's billing email with no CC/BCC header, and the order has
 * something to return (otherwise no link is issued). The raw token goes only
 * into this email body: it is printed here (with `esc_url()`), never passed
 * to a plugin hook, a log, a note or a cache. Every send issues a new link (a re-sent email gets its
 * own; all stay valid until the window ends). The HTML and plain parts of
 * one multipart send share one link: the token is held in memory only from
 * the first part until WooCommerce reports the send (`woocommerce_email_sent`),
 * so one send stores one token row (M13-lite; it used to store two).
 */
final class CompletedOrderLink {

	/**
	 * Tokens of the sends in progress, by email object and order ID.
	 *
	 * @var array<string, string>
	 */
	private static array $sending = array();

	/**
	 * Hook the block.
	 */
	public static function init(): void {
		add_action( 'woocommerce_email_after_order_table', array( self::class, 'render' ), 20, 4 );
		add_action( 'woocommerce_email_sent', array( self::class, 'forget' ), 10, 3 );
	}

	/**
	 * After a send: forget the token held for that email's parts.
	 *
	 * @param mixed $sent     Whether wp_mail() accepted the email.
	 * @param mixed $email_id Email ID.
	 * @param mixed $email    Email object.
	 */
	public static function forget( $sent = false, $email_id = '', $email = null ): void {
		if ( ! $email instanceof \WC_Email || array() === self::$sending ) {
			return;
		}

		$prefix = spl_object_id( $email ) . ':';
		foreach ( array_keys( self::$sending ) as $key ) {
			if ( 0 === strpos( $key, $prefix ) ) {
				unset( self::$sending[ $key ] );
			}
		}
	}

	/**
	 * Print the block.
	 *
	 * @param mixed $order         Order.
	 * @param mixed $sent_to_admin Whether this is the admin copy.
	 * @param mixed $plain_text    Plain text.
	 * @param mixed $email         Email.
	 */
	public static function render( $order, $sent_to_admin = false, $plain_text = false, $email = null ): void {
		$link = self::link( $order, (bool) $sent_to_admin, $email );
		if ( '' === $link ) {
			return;
		}

		$title = __( 'Return items from this order', 'dhyan-returns' );
		$text  = __( 'Need to send something back? Use this link to choose the items and start a return. It works until the return window for this order ends.', 'dhyan-returns' );

		if ( $plain_text ) {
			// WooCommerce turns esc_url()'s "&#038;" back into "&" when it builds the plain-text message (WC_Email::$plain_search),
			// and apostrophes are written as an entity it turns back into one (it deletes the one esc_html() writes).
			echo "\n" . esc_html( Emails::keep_apostrophes( wp_strip_all_tags( $title ) ) ) . "\n\n" . esc_html( Emails::keep_apostrophes( wp_strip_all_tags( $text ) ) ) . "\n" . esc_url( $link ) . "\n\n";
			return;
		}

		echo '<div class="dhyan-returns-start-link" style="margin-bottom: 40px;"><h2>' . esc_html( $title ) . '</h2><p>' . esc_html( $text ) . '</p><p><a class="link" href="' . esc_url( $link ) . '">' . esc_html( $title ) . '</a></p></div>';
	}

	/**
	 * The start link, not escaped (render() prints it with `esc_url()`), or
	 * '' when the block must not appear: the portal page URL with the token
	 * as one more query argument (43 characters of [A-Za-z0-9_-], checked by
	 * Grant).
	 *
	 * @param mixed $order         Order.
	 * @param bool  $sent_to_admin Admin copy.
	 * @param mixed $email         Email.
	 */
	private static function link( $order, bool $sent_to_admin, $email ): string {
		if ( $sent_to_admin || ! $order instanceof \WC_Order || ! $email instanceof \WC_Email || 'customer_completed_order' !== $email->id || $order->get_id() < 1 ) {
			return '';
		}

		if ( ! ( new SettingsStore() )->get()->adds_completed_email_link() ) {
			return '';
		}

		$page_id = Pages::guest_page_id();
		$page    = $page_id > 0 ? get_permalink( $page_id ) : false;
		if ( ! is_string( $page ) || '' === $page || ! self::only_billing( $order, $email ) ) {
			return '';
		}

		$key   = spl_object_id( $email ) . ':' . $order->get_id();
		$token = self::$sending[ $key ] ?? '';
		if ( '' === $token ) {
			try {
				$grant = ( new GuestAccess() )->issue_start_link( $order );
			} catch ( \RuntimeException $e ) {
				Emails::log( 'The "Return items" link was left out of a Completed order email: the link could not be stored.' );
				return '';
			}

			if ( null === $grant ) {
				return '';
			}

			$token                 = $grant->get_token();
			self::$sending[ $key ] = $token;
		}

		return Pages::with_token( $page, $token );
	}

	/**
	 * Whether the email goes to the order's billing email only.
	 *
	 * @param \WC_Order $order Order.
	 * @param \WC_Email $email Email.
	 */
	private static function only_billing( \WC_Order $order, \WC_Email $email ): bool {
		$billing   = strtolower( trim( (string) $order->get_billing_email() ) );
		$recipient = strtolower( trim( (string) $email->get_recipient() ) );

		if ( '' === $billing || $recipient !== $billing ) {
			return false;
		}

		return 1 !== preg_match( '/^[ \t]*(?:cc|bcc)[ \t]*:/im', (string) $email->get_headers() );
	}
}
