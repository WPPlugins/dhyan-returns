<?php
/**
 * Customer email: request completed (exchange, or a completion without money).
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
 * Sent when a request is completed without a refund or store credit (an
 * exchange), so a refund or a credit never sends two emails from the plugin.
 */
final class CustomerRequestCompleted extends RequestEmail {

	protected const SLUG = 'customer-request-completed';

	/**
	 * Title.
	 */
	protected function email_title(): string {
		return __( 'Return request completed', 'dhyan-returns' );
	}

	/**
	 * Description.
	 */
	protected function email_description(): string {
		return __( 'Sent to the customer when you complete an exchange. Refunds and store credit send their own email instead.', 'dhyan-returns' );
	}

	/**
	 * Default subject.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( 'Your return request {request_number} is complete', 'dhyan-returns' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'Return complete', 'dhyan-returns' );
	}

	/**
	 * View; nothing when a refund or credit is recorded.
	 *
	 * @param ReturnRequest $request    Request.
	 * @param \WC_Order     $order      Order.
	 * @param int           $related_id Unused.
	 * @return array<string, mixed>|null
	 */
	protected function build( ReturnRequest $request, \WC_Order $order, int $related_id ): ?array {
		if ( ! Triggers::completed_applies( $this->is_settled( $request->get_id() ) ) ) {
			return null;
		}

		return array(
			'items'    => $this->items( $request, $order ),
			'message'  => $this->transition_message( $request->get_id(), Status::COMPLETED ),
			'exchange' => Resolution::EXCHANGE === $request->get_resolution(),
		);
	}

	/**
	 * Preview.
	 *
	 * @return array<string, mixed>
	 */
	protected function preview_view(): array {
		return $this->preview_common( Resolution::EXCHANGE, Status::COMPLETED ) + array(
			'message'  => __( 'Example message from the store: your replacement is on its way.', 'dhyan-returns' ),
			'exchange' => true,
		);
	}
}
