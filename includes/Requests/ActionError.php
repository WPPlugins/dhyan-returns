<?php
/**
 * Error codes of request actions (transitions and resolutions).
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Requests;

defined( 'ABSPATH' ) || exit;

/**
 * Codes carried by `ValidationException` when a transition, a refund or a
 * store credit is refused. Nothing was written when one of them is thrown.
 * Codes only: never a value typed by anyone.
 */
final class ActionError {

	/** The order is locked by another action (shared with RequestValidator). */
	public const BUSY = RequestValidator::ERROR_BUSY;

	/** No request with that ID. */
	public const NOT_FOUND = 'request_not_found';

	/** The state machine does not allow this change for this actor. */
	public const INVALID_TRANSITION = 'invalid_transition';

	/** Someone else changed the request between the read and the write. */
	public const CHANGED = 'request_changed';

	/** A rejection needs a reason. */
	public const REASON_REQUIRED = 'reason_required';

	/** A message, reason or note is longer than 2000 characters. */
	public const TEXT_TOO_LONG = 'text_too_long';

	/** Completing before the refund or the store credit was recorded. */
	public const RESOLUTION_PENDING = 'resolution_pending';

	/** The request's resolution is not the one this action settles. */
	public const RESOLUTION_MISMATCH = 'resolution_mismatch';

	/** Not a known resolution. */
	public const RESOLUTION_INVALID = 'resolution_unknown';

	/** A refund or a store credit is already recorded for the request. */
	public const ALREADY_RESOLVED = 'already_resolved';

	/** Money may move only while the request is approved or received. */
	public const STATUS_INVALID = 'status_not_refundable';

	/** The order of the request no longer exists. */
	public const ORDER_MISSING = 'order_missing';

	/** A confirmed line is not an item of the request. */
	public const LINE_INVALID = 'line_invalid';

	/** A confirmed quantity is 0 or more than can be refunded. */
	public const QTY_INVALID = 'refund_qty_invalid';

	/** A confirmed line amount is negative, malformed or more than proposed. */
	public const AMOUNT_INVALID = 'amount_invalid';

	/** A confirmed tax amount is for another tax rate, malformed or more than proposed. */
	public const TAX_INVALID = 'tax_invalid';

	/** The shipping amount is malformed or more than is left to refund. */
	public const SHIPPING_INVALID = 'shipping_invalid';

	/** No line was confirmed. */
	public const NO_LINES = 'no_lines';

	/** The total is 0 or more than WooCommerce still allows to refund. */
	public const TOTAL_INVALID = 'total_invalid';

	/** The store credit amount is malformed, 0 or above the refundable value of the request. */
	public const CREDIT_AMOUNT_INVALID = 'credit_amount_invalid';

	/** The order has no billing email to restrict the coupon to. */
	public const NO_BILLING_EMAIL = 'no_billing_email';

	/** The order has no WooCommerce order withdrawal request (or the companion is not available). */
	public const WITHDRAWAL_MISSING = 'withdrawal_missing';

	/** The order's withdrawal request is already recorded as a request. */
	public const WITHDRAWAL_EXISTS = 'withdrawal_exists';

	/** The date the merchant was informed is malformed, in the future or before the order. */
	public const INFORMED_DATE_INVALID = 'informed_date_invalid';

	/** A recorded item is not a line of the order. */
	public const WITHDRAWAL_ITEM_INVALID = 'withdrawal_item_invalid';

	/** A recorded quantity is malformed or more than is left in the order. */
	public const WITHDRAWAL_QTY_INVALID = 'withdrawal_qty_invalid';

	/** No label file was sent, or the upload failed (M15). */
	public const LABEL_MISSING = 'label_missing';

	/** The label file is larger than the limit (M15). */
	public const LABEL_TOO_LARGE = 'label_too_large';

	/** The label file is not a PDF, PNG or JPEG file (by its content) (M15). */
	public const LABEL_TYPE_INVALID = 'label_type_invalid';

	/** A label file can be attached only while the request is requested, approved or received (M15). */
	public const LABEL_STATUS_INVALID = 'label_status_invalid';

	/** The label file could not be stored (M15). */
	public const LABEL_STORE_FAILED = 'label_store_failed';

	/** The request has no label file (M15). */
	public const LABEL_NOT_FOUND = 'label_not_found';

	/** The server's PHP has no fileinfo extension, so an uploaded file's type cannot be checked. */
	public const LABEL_CHECK_UNAVAILABLE = 'label_check_unavailable';

	/**
	 * All codes.
	 *
	 * @return string[]
	 */
	public static function codes(): array {
		return array(
			self::BUSY,
			self::NOT_FOUND,
			self::INVALID_TRANSITION,
			self::CHANGED,
			self::REASON_REQUIRED,
			self::TEXT_TOO_LONG,
			self::RESOLUTION_PENDING,
			self::RESOLUTION_MISMATCH,
			self::RESOLUTION_INVALID,
			self::ALREADY_RESOLVED,
			self::STATUS_INVALID,
			self::ORDER_MISSING,
			self::LINE_INVALID,
			self::QTY_INVALID,
			self::AMOUNT_INVALID,
			self::TAX_INVALID,
			self::SHIPPING_INVALID,
			self::NO_LINES,
			self::TOTAL_INVALID,
			self::CREDIT_AMOUNT_INVALID,
			self::NO_BILLING_EMAIL,
			self::WITHDRAWAL_MISSING,
			self::WITHDRAWAL_EXISTS,
			self::INFORMED_DATE_INVALID,
			self::WITHDRAWAL_ITEM_INVALID,
			self::WITHDRAWAL_QTY_INVALID,
			self::LABEL_MISSING,
			self::LABEL_TOO_LARGE,
			self::LABEL_TYPE_INVALID,
			self::LABEL_STATUS_INVALID,
			self::LABEL_STORE_FAILED,
			self::LABEL_NOT_FOUND,
			self::LABEL_CHECK_UNAVAILABLE,
		);
	}

	/**
	 * The errors of a ValidationException with one code.
	 *
	 * @param string $code    One of the constants.
	 * @param int    $item_id Order item ID the error is about (0 = the whole request).
	 * @return array<int, array{code: string, item_id: int}>
	 */
	public static function errors( string $code, int $item_id = 0 ): array {
		return array(
			array(
				'code'    => $code,
				'item_id' => max( 0, $item_id ),
			),
		);
	}
}
