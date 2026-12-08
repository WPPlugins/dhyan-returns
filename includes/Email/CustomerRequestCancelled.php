<?php
/**
 * Customer email: request cancelled.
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
 * Confirms to the customer that their request was cancelled.
 */
final class CustomerRequestCancelled extends RequestEmail {

	protected const SLUG = 'customer-request-cancelled';

	/**
	 * Title.
	 */
	protected function email_title(): string {
		return __( 'Return request cancelled', 'dhyan-returns' );
	}

	/**
	 * Description.
	 */
	protected function email_description(): string {
		return __( 'Sent to the customer to confirm that their return request was cancelled.', 'dhyan-returns' );
	}

	/**
	 * Default subject.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( 'Your return request {request_number} was cancelled', 'dhyan-returns' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'Return request cancelled', 'dhyan-returns' );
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
		return array( 'items' => $this->items( $request, $order ) );
	}

	/**
	 * Preview.
	 *
	 * @return array<string, mixed>
	 */
	protected function preview_view(): array {
		return $this->preview_common( Resolution::REFUND, Status::CANCELLED );
	}
}
