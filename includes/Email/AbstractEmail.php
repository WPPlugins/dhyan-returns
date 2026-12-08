<?php
/**
 * Shared parts of the plugin's WooCommerce emails.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Email;

defined( 'ABSPATH' ) || exit;

/**
 * Base of every Dhyan Returns email, a `WC_Email`, so WooCommerce's email
 * settings, styles, previews and email customizer plugins apply.
 *
 * Loaded only from the `woocommerce_email_classes` callback or later
 * (`WC_Email` exists only once WooCommerce's mailer is loaded).
 *
 * - Templates: `templates/emails/<slug>.php` and `templates/emails/plain/<slug>.php`,
 *   rendered with `wc_get_template_html()`; themes override them at
 *   `yourtheme/woocommerce/dhyan-returns/emails/…`. The template names held by
 *   WooCommerce (`dhyan-returns/emails/<slug>.php`) make its email settings
 *   screen show that same override path; `Emails::locate_core_template()`
 *   points it at the plugin's file.
 * - Templates get prepared values in `$view` (no email address, token or
 *   coupon code: template arguments pass through WooCommerce's template
 *   hooks). The two emails that carry a secret hand it over through a method
 *   of `$email` instead.
 * - Emails that carry a secret (`carries_secret()`) go only to the order's
 *   billing address: no CC/BCC fields or headers, and nothing is sent when a
 *   filter changed the recipient.
 * - Nothing is sent when the email is disabled, the recipient is missing or
 *   invalid, or its request or order no longer exists (fixed log text, no PII).
 */
abstract class AbstractEmail extends \WC_Email {

	/**
	 * Template slug, for example "customer-request-received"; also the ID after `dhyan_returns_`.
	 */
	protected const SLUG = '';

	/**
	 * Request number used in previews.
	 */
	public const PREVIEW_NUMBER = 'R-000123';

	/**
	 * Prepared values for the template.
	 *
	 * @var array<string, mixed>
	 */
	protected array $view = array();

	/**
	 * Whether the email is filled with preview data.
	 *
	 * @var bool
	 */
	protected bool $preview = false;

	/**
	 * The one address an email with a secret may go to.
	 *
	 * @var string
	 */
	protected string $billing_email = '';

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id             = self::id_for( static::SLUG );
		$this->customer_email = $this->for_customer();
		$this->title          = $this->email_title();
		$this->description    = $this->email_description();
		$this->template_html  = Emails::TEMPLATE_PREFIX . 'emails/' . static::SLUG . '.php';
		$this->template_plain = Emails::TEMPLATE_PREFIX . 'emails/plain/' . static::SLUG . '.php';
		$this->template_base  = DHYAN_RETURNS_PATH . 'templates/';
		$this->placeholders   = Triggers::placeholders();

		// WooCommerce 10.3+ groups emails on the settings screen.
		if ( property_exists( $this, 'email_group' ) ) {
			$this->email_group = Emails::GROUP;
		}

		// WooCommerce 11.2+: no CC/BCC fields on an email that carries a secret.
		if ( $this->carries_secret() && property_exists( $this, 'supports_cc_bcc' ) ) {
			$this->supports_cc_bcc = false;
		}

		parent::__construct();
	}

	/**
	 * Email ID for a template slug.
	 *
	 * @param string $slug Slug.
	 */
	public static function id_for( string $slug ): string {
		return 'dhyan_returns_' . str_replace( '-', '_', $slug );
	}

	/**
	 * Title on WooCommerce → Settings → Emails.
	 */
	abstract protected function email_title(): string;

	/**
	 * Description on WooCommerce → Settings → Emails.
	 */
	abstract protected function email_description(): string;

	/**
	 * Values for the preview on WooCommerce → Settings → Emails (fake data only).
	 *
	 * @return array<string, mixed>
	 */
	abstract protected function preview_view(): array;

	/**
	 * Whether the email goes to the customer (true) or the store (false).
	 */
	protected function for_customer(): bool {
		return true;
	}

	/**
	 * Whether the body holds a secret (access token or coupon code).
	 */
	public function carries_secret(): bool {
		return false;
	}

	/**
	 * WooCommerce's standard fields; no CC/BCC on an email with a secret.
	 *
	 * @return void
	 */
	public function init_form_fields() {
		parent::init_form_fields();

		if ( $this->carries_secret() ) {
			unset( $this->form_fields['cc'], $this->form_fields['bcc'] );
		}
	}

	/**
	 * Headers; an email with a secret never carries Cc or Bcc headers (also
	 * not from a saved CC/BCC option or the `woocommerce_email_headers` filter).
	 *
	 * @return string
	 */
	public function get_headers() {
		$headers = (string) parent::get_headers();

		if ( ! $this->carries_secret() ) {
			return $headers;
		}

		return (string) preg_replace( '/^[ \t]*(?:cc|bcc)[ \t]*:[^\n]*(?:\n|$)/im', '', $headers );
	}

	/**
	 * HTML body.
	 *
	 * @return string
	 */
	public function get_content_html() {
		return $this->render( false );
	}

	/**
	 * Plain-text body. The templates escape with `esc_html()`, which writes
	 * an apostrophe as `&#039;`; `Emails::keep_apostrophes()` turns it into
	 * `&#8217;`, which WooCommerce's plain-text conversion turns back into
	 * `'` (it would delete `&#039;`). This also covers theme overrides.
	 *
	 * @return string
	 */
	public function get_content_plain() {
		return Emails::keep_apostrophes( $this->render( true ) );
	}

	/**
	 * Prepared template values (tests and template overrides).
	 *
	 * @return array<string, mixed>
	 */
	public function get_view(): array {
		return $this->view;
	}

	/**
	 * Whether the email shows preview data.
	 */
	public function is_preview(): bool {
		return $this->preview;
	}

	/**
	 * Fill the email with fake data for WooCommerce's email preview
	 * (`woocommerce_prepare_email_for_preview`, WooCommerce 9.6+). The order is
	 * WooCommerce's own dummy order.
	 */
	public function prepare_preview(): void {
		$this->preview      = true;
		$this->view         = $this->preview_view();
		$this->placeholders = array_merge( $this->placeholders, array( '{request_number}' => self::PREVIEW_NUMBER ) );
	}

	/**
	 * Render a template.
	 *
	 * @param bool $plain Plain text.
	 */
	protected function render( bool $plain ): string {
		$template = (string) ( $plain ? $this->template_plain : $this->template_html );
		$previous = Emails::rendering( $this );

		try {
			return (string) wc_get_template_html(
				Emails::template_name( $template ),
				array(
					'order'              => $this->object,
					'email_heading'      => $this->get_heading(),
					'additional_content' => $this->get_additional_content(),
					'sent_to_admin'      => ! $this->for_customer(),
					'plain_text'         => $plain,
					'email'              => $this,
					'view'               => $this->view,
				),
				Emails::TEMPLATE_PATH,
				DHYAN_RETURNS_PATH . 'templates/'
			);
		} finally {
			Emails::rendering( $previous );
		}
	}

	/**
	 * Send the prepared email when it is enabled and has a valid recipient.
	 */
	protected function deliver(): bool {
		if ( ! $this->is_enabled() ) {
			return false;
		}

		$recipient = trim( (string) $this->get_recipient() );
		if ( '' === $recipient ) {
			Emails::log( 'A Dhyan Returns email (' . $this->id . ') was not sent: there is no valid recipient.' );
			return false;
		}

		if ( $this->carries_secret() && ! self::same_address( $recipient, $this->billing_email ) ) {
			Emails::log( 'A Dhyan Returns email (' . $this->id . ') was not sent: its recipient was changed, and it may only go to the order\'s billing email.' );
			return false;
		}

		return (bool) $this->send( $recipient, $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
	}

	/**
	 * The order's billing email when it is valid, otherwise ''.
	 *
	 * @param \WC_Order $order Order.
	 */
	protected static function billing_email_of( \WC_Order $order ): string {
		$email = sanitize_email( (string) $order->get_billing_email() );

		return '' !== $email && is_email( $email ) ? $email : '';
	}

	/**
	 * Whether a recipient list is exactly one address equal to the expected one.
	 *
	 * @param string $recipient Recipient list from get_recipient().
	 * @param string $expected  Expected address.
	 */
	protected static function same_address( string $recipient, string $expected ): bool {
		return '' !== $expected && false === strpos( $recipient, ',' ) && strtolower( trim( $recipient ) ) === strtolower( trim( $expected ) );
	}

	/**
	 * Forget the data of the last email (the mailer keeps one instance per page load).
	 */
	protected function reset(): void {
		$this->object        = false;
		$this->view          = array();
		$this->preview       = false;
		$this->billing_email = '';
		$this->placeholders  = array_merge( $this->placeholders, Triggers::placeholders() );
		if ( $this->for_customer() ) {
			$this->recipient = '';
		}
	}

	/**
	 * Money as plain text in a currency (for example "€15.00").
	 *
	 * @param string $amount   Decimal amount.
	 * @param string $currency Currency code.
	 */
	protected static function money( string $amount, string $currency ): string {
		$args = '' !== $currency ? array( 'currency' => $currency ) : array();

		return trim( html_entity_decode( wp_strip_all_tags( (string) wc_price( (float) $amount, $args ) ), ENT_QUOTES, 'UTF-8' ) );
	}
}
