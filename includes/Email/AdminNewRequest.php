<?php
/**
 * Merchant email: new return request.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Email;

use DhyanSoftware\Returns\Domain\Resolution;
use DhyanSoftware\Returns\Domain\ReturnRequest;
use DhyanSoftware\Returns\Domain\Status;

defined( 'ABSPATH' ) || exit;

/**
 * Tells the store about a new request: request and order number (with a
 * link to the order screen), items with quantities, reasons and the
 * customer's comment as text. No billing address, phone or customer email.
 */
final class AdminNewRequest extends RequestEmail {

	protected const SLUG = 'new-request';

	/**
	 * Constructor: recipient from the settings, default the site's admin email.
	 */
	public function __construct() {
		parent::__construct();

		$this->recipient = (string) $this->get_option( 'recipient', get_option( 'admin_email' ) );
	}

	/**
	 * Goes to the store.
	 */
	protected function for_customer(): bool {
		return false;
	}

	/**
	 * Title.
	 */
	protected function email_title(): string {
		return __( 'New return request', 'dhyan-returns' );
	}

	/**
	 * Description.
	 */
	protected function email_description(): string {
		return __( 'Sent to the chosen recipient(s) when a customer submits a return request.', 'dhyan-returns' );
	}

	/**
	 * Default subject.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( '[{site_title}]: New return request {request_number} for order #{order_number}', 'dhyan-returns' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'New return request: {request_number}', 'dhyan-returns' );
	}

	/**
	 * Standard fields plus the recipient.
	 *
	 * @return void
	 */
	public function init_form_fields() {
		parent::init_form_fields();

		$this->form_fields = array_merge(
			array_slice( $this->form_fields, 0, 1, true ),
			array(
				'recipient' => array(
					'title'       => __( 'Recipient(s)', 'dhyan-returns' ),
					'type'        => 'text',
					/* translators: %s: the site's admin email address. */
					'description' => sprintf( __( 'Enter recipients (comma separated) for this email. Defaults to %s.', 'dhyan-returns' ), '<code>' . esc_html( (string) get_option( 'admin_email' ) ) . '</code>' ),
					'placeholder' => '',
					'default'     => '',
					'desc_tip'    => true,
				),
			),
			array_slice( $this->form_fields, 1, null, true )
		);
	}

	/**
	 * View.
	 *
	 * @param ReturnRequest $request    Request.
	 * @param \WC_Order     $order      Order.
	 * @param int           $related_id Unused.
	 * @return array<string, mixed>
	 */
	protected function build( ReturnRequest $request, \WC_Order $order, int $related_id ): array {
		return array(
			'items'     => $this->items( $request, $order, true ),
			'order_url' => (string) $order->get_edit_order_url(),
			'guest'     => ReturnRequest::SOURCE_GUEST === $request->get_source(),
		);
	}

	/**
	 * Preview.
	 *
	 * @return array<string, mixed>
	 */
	protected function preview_view(): array {
		return $this->preview_common( Resolution::REFUND, Status::REQUESTED ) + array(
			'order_url' => admin_url( 'admin.php?page=wc-orders' ),
			'guest'     => false,
		);
	}
}
