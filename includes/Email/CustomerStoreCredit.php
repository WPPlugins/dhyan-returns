<?php
/**
 * Customer email: store credit issued, with the coupon code.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Email;

use DhyanSoftware\Returns\Domain\RequestEvent;
use DhyanSoftware\Returns\Domain\Resolution;
use DhyanSoftware\Returns\Domain\ReturnRequest;
use DhyanSoftware\Returns\Domain\Status;

defined( 'ABSPATH' ) || exit;

/**
 * Sent after the store credit coupon of a request is recorded: the coupon
 * code, the amount, the expiry and how to use it.
 *
 * The code is read here from the `WC_Coupon` by the ID the action passed,
 * and only after checking that the request's credit event names that coupon
 * and that the coupon is restricted to the order's billing email. It is held
 * in this object only while the email is sent (templates read it with
 * `$email->get_coupon_code()`, never through template arguments), and the
 * email goes only to that billing email (no CC/BCC, no changed recipient).
 */
final class CustomerStoreCredit extends RequestEmail {

	protected const SLUG = 'customer-store-credit';

	/**
	 * Coupon code in previews (fake).
	 */
	public const PREVIEW_CODE = 'rc-preview000000000000000000';

	/**
	 * Coupon code of the email being sent.
	 *
	 * @var string
	 */
	private string $coupon_code = '';

	/**
	 * Title.
	 */
	protected function email_title(): string {
		return __( 'Return store credit issued', 'dhyan-returns' );
	}

	/**
	 * Description.
	 */
	protected function email_description(): string {
		return __( 'Sent to the customer with the store credit coupon code for their return request. It goes only to the order\'s billing email.', 'dhyan-returns' );
	}

	/**
	 * Holds a coupon code.
	 */
	public function carries_secret(): bool {
		return true;
	}

	/**
	 * Default subject (never the code).
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( 'Your store credit for return request {request_number}', 'dhyan-returns' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'Your store credit', 'dhyan-returns' );
	}

	/**
	 * The coupon code of the email being rendered ('' outside a send).
	 *
	 * Only letters, digits, "-" and "_" (checked before sending), so it is
	 * printed as it is: escaping functions would hand it to their filters.
	 */
	public function get_coupon_code(): string {
		return $this->coupon_code;
	}

	/**
	 * Whether a code has the expected format: letters, digits, "-" and "_"
	 * only (the plugin's codes are `rc-` + 24 hex). Templates still print it
	 * with esc_html().
	 *
	 * @param string $code Coupon code.
	 */
	public static function is_printable_code( string $code ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9_-]{1,100}$/', $code );
	}

	/**
	 * Fill a preview with the fake code.
	 */
	public function prepare_preview(): void {
		parent::prepare_preview();
		$this->coupon_code = self::PREVIEW_CODE;
	}

	/**
	 * Forget the code.
	 */
	protected function reset(): void {
		parent::reset();
		$this->coupon_code = '';
	}

	/**
	 * View: the coupon of the request's credit event.
	 *
	 * @param ReturnRequest $request   Request.
	 * @param \WC_Order     $order     Order.
	 * @param int           $coupon_id WooCommerce coupon ID.
	 * @return array<string, mixed>|null
	 */
	protected function build( ReturnRequest $request, \WC_Order $order, int $coupon_id ): ?array {
		$event = $coupon_id > 0 ? $this->event_for( $request->get_id(), RequestEvent::TYPE_CREDIT, 'coupon_id', $coupon_id ) : null;
		if ( null === $event ) {
			Emails::log( 'A Dhyan Returns email (' . $this->id . ') was not sent: the coupon is not recorded for its return request.' );
			return null;
		}

		$coupon = new \WC_Coupon( $coupon_id );
		$code   = (string) $coupon->get_code( 'edit' );
		if ( $coupon->get_id() !== $coupon_id || ! self::is_printable_code( $code ) || 'publish' !== $coupon->get_status( 'edit' ) ) {
			Emails::log( 'A Dhyan Returns email (' . $this->id . ') was not sent: the store credit coupon no longer exists.' );
			return null;
		}

		$allowed = array_map( 'strtolower', array_map( 'trim', array_map( 'strval', (array) $coupon->get_email_restrictions( 'edit' ) ) ) );
		if ( ! in_array( strtolower( $this->billing_email ), $allowed, true ) ) {
			Emails::log( 'A Dhyan Returns email (' . $this->id . ') was not sent: the coupon is not restricted to the order\'s current billing email.' );
			return null;
		}

		$data     = $event->get_data();
		$currency = is_string( $data['currency'] ?? null ) ? $data['currency'] : '';
		$expires  = $coupon->get_date_expires( 'edit' );

		$this->coupon_code = $code;

		return array(
			'amount'  => self::money( (string) $coupon->get_amount( 'edit' ), $currency ),
			'expires' => null !== $expires ? (string) wc_format_datetime( $expires ) : '',
		);
	}

	/**
	 * Preview.
	 *
	 * @return array<string, mixed>
	 */
	protected function preview_view(): array {
		return $this->preview_common( Resolution::STORE_CREDIT, Status::COMPLETED ) + array(
			'amount'  => self::money( '15.00', '' ),
			'expires' => '',
		);
	}
}
