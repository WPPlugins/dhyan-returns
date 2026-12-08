<?php
/**
 * Customer email: the guest access link.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Email;

use DhyanSoftware\Returns\Access\AccessGrant;
use DhyanSoftware\Returns\Portal\Pages;

defined( 'ABSPATH' ) || exit;

/**
 * The one-time link a guest asked for on the returns page (M5's message, now
 * a `WC_Email`). Always enabled: guests cannot open the portal without it, so
 * it has no "Enable" field and `is_enabled()` is always true; the subject,
 * heading, additional content and type stay editable.
 *
 * The raw token is held in this object only while the email is sent and
 * reaches the template through `$email->get_link()`, never as a template
 * argument or a plugin hook; the templates print it with `esc_url()`. The
 * email goes only to the order's billing email (no CC/BCC, no changed
 * recipient).
 */
final class CustomerAccessLink extends AbstractEmail {

	protected const SLUG = 'customer-access-link';

	/**
	 * The grant being sent.
	 *
	 * @var AccessGrant|null
	 */
	private ?AccessGrant $grant = null;

	/**
	 * Portal page URL of the grant being sent (built on the server).
	 *
	 * @var string
	 */
	private string $base_url = '';

	/**
	 * Title.
	 */
	protected function email_title(): string {
		return __( 'Return access link (guests)', 'dhyan-returns' );
	}

	/**
	 * Description.
	 */
	protected function email_description(): string {
		return __( 'Sent to a guest who asks to return items on the returns page: a one-time link to their order, valid for 60 minutes. Always sent, because guests cannot start a return without it; it goes only to the order\'s billing email.', 'dhyan-returns' );
	}

	/**
	 * Holds a token.
	 */
	public function carries_secret(): bool {
		return true;
	}

	/**
	 * Always enabled.
	 *
	 * @return bool
	 */
	public function is_enabled() {
		return true;
	}

	/**
	 * Standard fields without "Enable/Disable".
	 *
	 * @return void
	 */
	public function init_form_fields() {
		parent::init_form_fields();
		unset( $this->form_fields['enabled'] );
	}

	/**
	 * Default subject (the M5 text).
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( '[{site_title}] Your link to return items from order #{order_number}', 'dhyan-returns' );
	}

	/**
	 * Default heading (the M5 text).
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'Start your return', 'dhyan-returns' );
	}

	/**
	 * Send the link of a grant to its order's billing email.
	 *
	 * @param AccessGrant $grant    Issued access token.
	 * @param string      $base_url Guest portal page URL (built on the server).
	 * @return bool Whether WordPress accepted the email.
	 */
	public function trigger_link( AccessGrant $grant, string $base_url ): bool {
		$this->reset(); // Nothing from a preview or an earlier email carries over.
		$this->setup_locale();

		try {
			$order = wc_get_order( $grant->get_order_id() );
			if ( ! $order instanceof \WC_Order ) {
				Emails::log( 'A Dhyan Returns email (' . $this->id . ') was not sent: the order no longer exists.' );
				return false;
			}

			$this->billing_email = self::billing_email_of( $order );
			if ( '' === $this->billing_email ) {
				Emails::log( 'A Dhyan Returns email (' . $this->id . ') was not sent: the order has no valid billing email.' );
				return false;
			}

			$this->object       = $order;
			$this->recipient    = $this->billing_email;
			$this->grant        = $grant;
			$this->base_url     = $base_url;
			$date               = $order->get_date_created();
			$this->placeholders = array_merge(
				$this->placeholders,
				Triggers::placeholders( (string) $order->get_order_number(), null !== $date ? (string) wc_format_datetime( $date ) : '' )
			);
			$this->view         = array( 'order_number' => (string) $order->get_order_number() );

			return $this->deliver();
		} finally {
			$this->restore_locale();
			$this->reset();
		}
	}

	/**
	 * The link of the email being rendered ('' outside a send), not escaped:
	 * print it with `esc_url()`. The portal page URL with the token as one
	 * more query argument (43 characters of [A-Za-z0-9_-], checked by Grant).
	 *
	 * In a plain-text email `esc_url()` writes `&` as `&#038;`; WooCommerce
	 * turns that back into `&` when it builds the plain-text message
	 * (`WC_Email::$plain_search`), so the link works there too.
	 */
	public function get_link(): string {
		if ( $this->preview ) {
			$token = 'preview';
		} elseif ( null !== $this->grant ) {
			$token = $this->grant->get_token();
		} else {
			return '';
		}

		if ( '' === $this->base_url ) {
			return '';
		}

		return Pages::with_token( $this->base_url, $token );
	}

	/**
	 * Preview: a fake token on the portal page.
	 */
	public function prepare_preview(): void {
		parent::prepare_preview();
		$this->base_url = Pages::guest_url();
	}

	/**
	 * Forget the grant.
	 */
	protected function reset(): void {
		parent::reset();
		$this->grant    = null;
		$this->base_url = '';
	}

	/**
	 * Preview.
	 *
	 * @return array<string, mixed>
	 */
	protected function preview_view(): array {
		return array(
			'order_number' => $this->object instanceof \WC_Order ? (string) $this->object->get_order_number() : '12345',
		);
	}
}
