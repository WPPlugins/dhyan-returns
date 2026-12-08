<?php
/**
 * What anonymising a return request changes and what it keeps.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Privacy;

use DateTimeImmutable;
use DhyanSoftware\Returns\Domain\Actor;
use DhyanSoftware\Returns\Domain\RequestEvent;
use DhyanSoftware\Returns\Domain\RowFormat;
use DhyanSoftware\Returns\Domain\Status;

defined( 'ABSPATH' ) || exit;

/**
 * Pure rules shared by the eraser and the retention job (one code path).
 *
 * Changed: the request's `customer_email` (→ the anonymised placeholder),
 * `customer_id` (→ 0), its `data` JSON (+ `anonymised_at`), every line's
 * customer comment and the body of every event the customer wrote.
 * Kept: IDs, public ID, number, order ID, type, status, outcome, source,
 * currency, every date (created, updated, due, closed), quantities, reason
 * codes, order item and product IDs, restock flags, event types, visibility,
 * merchant-written texts and the refund / credit event data (refund_id,
 * coupon_id, amounts): they belong to the store's order and accounting
 * history.
 *
 * Plain PHP (no WordPress), unit-tested.
 */
final class Anonymisation {

	/** Key of the marker in the request's `data` JSON. */
	public const MARKER = 'anonymised_at';

	/** What WordPress's wp_privacy_anonymize_data( 'email' ) returns. */
	public const FALLBACK_EMAIL = 'deleted@site.invalid';

	/** Longest value the customer_email column holds. */
	public const MAX_EMAIL_LENGTH = 190;

	/**
	 * Whether a request's data carries the marker.
	 *
	 * @param array<string, mixed> $data Request data.
	 */
	public static function is_anonymised( array $data ): bool {
		return isset( $data[ self::MARKER ] ) && is_string( $data[ self::MARKER ] ) && '' !== $data[ self::MARKER ];
	}

	/**
	 * Whether a request in this status may be anonymised: only closed ones
	 * (rejected, cancelled, completed). Open requests are still being handled.
	 *
	 * @param string $status Request status.
	 */
	public static function can_anonymise( string $status ): bool {
		return Status::is_valid( $status ) && Status::is_final( $status );
	}

	/**
	 * The placeholder email to store: the anonymiser's value when it fits the
	 * column and has an "@", the WordPress default otherwise.
	 *
	 * @param mixed $anonymised Value from wp_privacy_anonymize_data( 'email' ) (filterable).
	 */
	public static function placeholder_email( $anonymised ): string {
		if ( ! is_string( $anonymised ) ) {
			return self::FALLBACK_EMAIL;
		}

		$anonymised = trim( $anonymised );
		if ( '' === $anonymised || strlen( $anonymised ) > self::MAX_EMAIL_LENGTH || false === strpos( $anonymised, '@' ) ) {
			return self::FALLBACK_EMAIL;
		}

		return $anonymised;
	}

	/**
	 * The new values of the request columns that change; nothing else is written.
	 *
	 * @param array<string, mixed> $data        Current request data.
	 * @param string               $placeholder Placeholder email.
	 * @param DateTimeImmutable    $now         Time of the anonymisation (UTC).
	 * @return array{customer_email: string, customer_id: int, data: array<string, mixed>}
	 */
	public static function request_changes( array $data, string $placeholder, DateTimeImmutable $now ): array {
		$data[ self::MARKER ] = (string) RowFormat::format_datetime( $now );
		// The return label / instructions file (M15; it may hold an address) is deleted with the anonymisation.
		unset( $data[ \DhyanSoftware\Returns\Files\LabelRules::DATA_KEY ] );

		return array(
			'customer_email' => $placeholder,
			'customer_id'    => 0,
			'data'           => $data,
		);
	}

	/**
	 * A line comment after anonymisation: an empty comment stays empty,
	 * any other becomes the placeholder text.
	 *
	 * @param string $comment     Customer comment.
	 * @param string $placeholder Placeholder text.
	 */
	public static function comment( string $comment, string $placeholder ): string {
		return '' === trim( $comment ) ? $comment : $placeholder;
	}

	/**
	 * Whether an event's body is anonymised: only texts the customer wrote.
	 *
	 * @param RequestEvent $event Event.
	 */
	public static function changes_event( RequestEvent $event ): bool {
		return Actor::CUSTOMER === $event->get_actor_type() && '' !== trim( $event->get_body() );
	}

	/**
	 * Why an anonymised request is kept (reported as retained by the eraser).
	 *
	 * @param bool $refund Whether a WooCommerce refund is recorded for the request.
	 * @param bool $credit Whether store credit is recorded for the request.
	 * @return string One of '', 'refund', 'credit', 'refund_and_credit'.
	 */
	public static function retention_reason( bool $refund, bool $credit ): string {
		if ( $refund && $credit ) {
			return 'refund_and_credit';
		}
		if ( $refund ) {
			return 'refund';
		}

		return $credit ? 'credit' : '';
	}
}
