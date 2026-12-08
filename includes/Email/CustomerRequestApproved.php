<?php
/**
 * Customer email: request approved, with the return instructions.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Email;

use DhyanSoftware\Returns\Domain\Resolution;
use DhyanSoftware\Returns\Domain\ReturnRequest;
use DhyanSoftware\Returns\Domain\Status;
use DhyanSoftware\Returns\Requests\ReturnInstructions;

defined( 'ABSPATH' ) || exit;

/**
 * Sent when the merchant approves a request: the merchant's message, the
 * return instructions (merchant HTML, `wp_kses_post()`) and the return
 * address from the settings. Instructions and address only when the items
 * come back; a `refund_only` request gets a "nothing to send back" line
 * instead (`Requests\ReturnInstructions`, the same rule as the request page).
 */
final class CustomerRequestApproved extends RequestEmail {

	protected const SLUG = 'customer-request-approved';

	/**
	 * Title.
	 */
	protected function email_title(): string {
		return __( 'Return request approved', 'dhyan-returns' );
	}

	/**
	 * Description.
	 */
	protected function email_description(): string {
		return __( 'Sent to the customer when you approve their return request, with your message, the return instructions and the return address (WooCommerce → Settings → Returns).', 'dhyan-returns' );
	}

	/**
	 * Default subject.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( 'Your return request {request_number} is approved', 'dhyan-returns' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'Return approved', 'dhyan-returns' );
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
		$texts = ReturnInstructions::for_request( $request, $this->settings() );

		return array(
			'items'        => $this->items( $request, $order ),
			'message'      => $this->transition_message( $request->get_id(), Status::APPROVED ),
			'instructions' => wp_kses_post( $texts['instructions'] ),
			'address'      => $texts['address'],
			'no_return'    => $texts['no_return'],
			// A file the customer can download from the request page (M15); the email links to that page, never to the file.
			'label'        => \DhyanSoftware\Returns\Files\LabelRules::customer_may_download( $request->get_status() ) && null !== \DhyanSoftware\Returns\Files\LabelService::label( $request ),
		);
	}

	/**
	 * Preview.
	 *
	 * @return array<string, mixed>
	 */
	protected function preview_view(): array {
		return $this->preview_common( Resolution::REFUND, Status::APPROVED ) + array(
			'message'      => __( 'Example message from the store: thank you, please send the item back within 14 days.', 'dhyan-returns' ),
			'instructions' => '<p>' . esc_html__( 'Example instructions: pack the item in its original box and include the request number.', 'dhyan-returns' ) . '</p>',
			'address'      => __( "Example Returns Desk\n1 Example Street\nExample City", 'dhyan-returns' ),
			'no_return'    => '',
			'label'        => true,
		);
	}
}
