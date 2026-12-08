<?php
/**
 * Customer email: request rejected, with the reason.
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
 * Sent when the merchant rejects a request, with the reason they gave.
 */
final class CustomerRequestRejected extends RequestEmail {

	protected const SLUG = 'customer-request-rejected';

	/**
	 * Title.
	 */
	protected function email_title(): string {
		return __( 'Return request rejected', 'dhyan-returns' );
	}

	/**
	 * Description.
	 */
	protected function email_description(): string {
		return __( 'Sent to the customer when you reject their return request, with the reason you gave.', 'dhyan-returns' );
	}

	/**
	 * Default subject.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( 'Update on your return request {request_number}', 'dhyan-returns' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'Return request not approved', 'dhyan-returns' );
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
			'items'  => $this->items( $request, $order ),
			'reason' => $this->transition_message( $request->get_id(), Status::REJECTED ),
		);
	}

	/**
	 * Preview.
	 *
	 * @return array<string, mixed>
	 */
	protected function preview_view(): array {
		return $this->preview_common( Resolution::REFUND, Status::REJECTED ) + array(
			'reason' => __( 'Example reason: the return window for this order has ended.', 'dhyan-returns' ),
		);
	}
}
