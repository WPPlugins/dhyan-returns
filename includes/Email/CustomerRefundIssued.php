<?php
/**
 * Customer email: refund issued.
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
 * Sent after the WooCommerce refund of a request is recorded: the amount in
 * the order currency and how the money comes back (gateway or manual), as the
 * request's refund event recorded it.
 *
 * WooCommerce also sends its own "Refunded order" email for every refund; it
 * is not suppressed, and this one names the return request.
 */
final class CustomerRefundIssued extends RequestEmail {

	protected const SLUG = 'customer-refund-issued';

	/**
	 * Title.
	 */
	protected function email_title(): string {
		return __( 'Return refund issued', 'dhyan-returns' );
	}

	/**
	 * Description.
	 */
	protected function email_description(): string {
		return __( 'Sent to the customer when the refund for their return request is created. WooCommerce also sends its own "Refunded order" email for every refund.', 'dhyan-returns' );
	}

	/**
	 * Default subject.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( 'Your refund for return request {request_number}', 'dhyan-returns' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'Refund issued', 'dhyan-returns' );
	}

	/**
	 * View: the refund event of the refund ID from the action.
	 *
	 * @param ReturnRequest $request   Request.
	 * @param \WC_Order     $order     Order.
	 * @param int           $refund_id WooCommerce refund ID.
	 * @return array<string, mixed>|null
	 */
	protected function build( ReturnRequest $request, \WC_Order $order, int $refund_id ): ?array {
		$event = $this->event_for( $request->get_id(), RequestEvent::TYPE_REFUND, 'refund_id', $refund_id );
		if ( null === $event ) {
			Emails::log( 'A Dhyan Returns email (' . $this->id . ') was not sent: the refund is not recorded for its return request.' );
			return null;
		}

		$data     = $event->get_data();
		$currency = is_string( $data['currency'] ?? null ) && '' !== $data['currency'] ? $data['currency'] : (string) $order->get_currency();

		return array(
			'items'   => $this->items( $request, $order ),
			'amount'  => self::money( (string) ( $data['amount'] ?? '0' ), $currency ),
			'gateway' => true === ( $data['gateway'] ?? false ),
		);
	}

	/**
	 * Preview.
	 *
	 * @return array<string, mixed>
	 */
	protected function preview_view(): array {
		return $this->preview_common( Resolution::REFUND, Status::COMPLETED ) + array(
			'amount'  => self::money( '15.00', '' ),
			'gateway' => true,
		);
	}
}
