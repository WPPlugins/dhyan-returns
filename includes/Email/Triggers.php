<?php
/**
 * Which email an event sends.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Email;

use DhyanSoftware\Returns\Domain\ReturnRequest;
use DhyanSoftware\Returns\Domain\Status;

defined( 'ABSPATH' ) || exit;

/**
 * Pure rules: the email type of each plugin event, the queue key and the
 * placeholders. Unit-tested.
 */
final class Triggers {

	public const RECEIVED    = 'received';
	public const NEW_REQUEST = 'new_request';
	public const APPROVED    = 'approved';
	public const REJECTED    = 'rejected';
	public const CANCELLED   = 'cancelled';
	public const COMPLETED   = 'completed';
	public const REFUND      = 'refund';
	public const CREDIT      = 'credit';

	/**
	 * Placeholders every Dhyan Returns email adds to WooCommerce's own
	 * ({site_title}, {site_address}, {site_url}, {store_email}).
	 */
	public const PLACEHOLDERS = array( '{order_number}', '{order_date}', '{request_number}' );

	/**
	 * Emails of a new request: the customer's confirmation and the merchant's
	 * notice. None for a WooCommerce order withdrawal request the merchant
	 * recorded (source `withdrawal`, M10): WooCommerce already emailed the
	 * customer and the store when the form was sent, and the merchant made
	 * this request themselves. The customer hears from the next step.
	 *
	 * @param string $source Request source (a ReturnRequest::SOURCE_* value).
	 * @return string[]
	 */
	public static function for_created( string $source = '' ): array {
		if ( ReturnRequest::SOURCE_WITHDRAWAL === $source ) {
			return array();
		}

		return array( self::RECEIVED, self::NEW_REQUEST );
	}

	/**
	 * The email of a status change, or null when the change sends none.
	 *
	 * `received` sends nothing (the customer hears at completion). The
	 * `completed` email is decided again when it is sent
	 * ({@see self::completed_applies()}).
	 *
	 * @param string $to New status.
	 */
	public static function for_status( string $to ): ?string {
		switch ( $to ) {
			case Status::APPROVED:
				return self::APPROVED;
			case Status::REJECTED:
				return self::REJECTED;
			case Status::CANCELLED:
				return self::CANCELLED;
			case Status::COMPLETED:
				return self::COMPLETED;
			default:
				return null;
		}
	}

	/**
	 * Whether the "completed" email is sent: only when no refund and no store
	 * credit is recorded (an exchange, or a completion without money), because
	 * the refund or credit email already told the customer.
	 *
	 * @param bool $settled Whether a refund or credit event exists for the request.
	 */
	public static function completed_applies( bool $settled ): bool {
		return ! $settled;
	}

	/**
	 * Queue key: one email per type and request per page load.
	 *
	 * @param string $type       Email type.
	 * @param int    $request_id Request ID.
	 */
	public static function key( string $type, int $request_id ): string {
		return $type . ':' . $request_id;
	}

	/**
	 * Placeholder values.
	 *
	 * @param string $order_number   Order number.
	 * @param string $order_date     Formatted order date.
	 * @param string $request_number Request number ('' when the email has no request).
	 * @return array<string, string>
	 */
	public static function placeholders( string $order_number = '', string $order_date = '', string $request_number = '' ): array {
		return array_combine( self::PLACEHOLDERS, array( $order_number, $order_date, $request_number ) );
	}
}
