<?php
/**
 * Customer-facing texts of the portal.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Portal;

use DhyanSoftware\Returns\Domain\Resolution;
use DhyanSoftware\Returns\Domain\Status;
use DhyanSoftware\Returns\Eligibility\EligibilityResult;
use DhyanSoftware\Returns\Eligibility\ItemEligibility;
use DhyanSoftware\Returns\Requests\RequestValidator;

defined( 'ABSPATH' ) || exit;

/**
 * Translatable labels for statuses, outcomes, reasons, notices and errors.
 */
final class Labels {

	/**
	 * Status label.
	 *
	 * @param string $status Status.
	 */
	public static function status( string $status ): string {
		$labels = array(
			Status::REQUESTED => __( 'Requested', 'dhyan-returns' ),
			Status::APPROVED  => __( 'Approved', 'dhyan-returns' ),
			Status::REJECTED  => __( 'Rejected', 'dhyan-returns' ),
			Status::RECEIVED  => __( 'Received', 'dhyan-returns' ),
			Status::COMPLETED => __( 'Completed', 'dhyan-returns' ),
			Status::CANCELLED => __( 'Cancelled', 'dhyan-returns' ),
		);

		return $labels[ $status ] ?? $status;
	}

	/**
	 * Outcome label.
	 *
	 * @param string $resolution Resolution.
	 */
	public static function resolution( string $resolution ): string {
		$labels = array(
			Resolution::REFUND       => __( 'Refund', 'dhyan-returns' ),
			Resolution::EXCHANGE     => __( 'Exchange', 'dhyan-returns' ),
			Resolution::STORE_CREDIT => __( 'Store credit', 'dhyan-returns' ),
		);

		return $labels[ $resolution ] ?? $resolution;
	}

	/**
	 * Why an order line cannot be returned, in words.
	 *
	 * @param string $reason ItemEligibility reason.
	 */
	public static function item_reason( string $reason ): string {
		switch ( $reason ) {
			case ItemEligibility::REASON_FINAL_SALE:
				return __( 'Final sale: this item cannot be returned.', 'dhyan-returns' );
			case ItemEligibility::REASON_FULLY_RETURNED:
				return __( 'Already returned, refunded or in an open return request.', 'dhyan-returns' );
			case ItemEligibility::REASON_WINDOW_EXPIRED:
				return __( 'The return period for this item has ended.', 'dhyan-returns' );
			default:
				return __( 'This item cannot be returned.', 'dhyan-returns' );
		}
	}

	/**
	 * Why an order cannot be returned, in words.
	 *
	 * @param string $reason EligibilityResult order reason.
	 */
	public static function order_reason( string $reason ): string {
		switch ( $reason ) {
			case EligibilityResult::ORDER_DISABLED:
				return __( 'Returns are not available at the moment.', 'dhyan-returns' );
			case EligibilityResult::ORDER_WINDOW_EXPIRED:
				return __( 'The return period for this order has ended.', 'dhyan-returns' );
			case EligibilityResult::ORDER_STATUS:
				return __( 'This order cannot be returned yet. Returns open once the order is complete.', 'dhyan-returns' );
			default:
				return __( 'This order has no items that can be returned.', 'dhyan-returns' );
		}
	}

	/**
	 * A notice: its type (`success`, `info` or `error`) and text.
	 *
	 * @param string $code Notices code.
	 * @return array{type: string, text: string}|null
	 */
	public static function notice( string $code ): ?array {
		switch ( $code ) {
			case Notices::LINK_SENT:
				return self::entry( 'info', __( 'If the details match an order, we have emailed you a link. It expires in 60 minutes.', 'dhyan-returns' ) );
			case Notices::RATE_LIMITED:
				return self::entry( 'error', __( 'Too many attempts. Please try again later.', 'dhyan-returns' ) );
			case Notices::LINK_INVALID:
				return self::entry( 'error', __( 'This link has expired or was already used. Ask for a new one.', 'dhyan-returns' ) );
			case Notices::NOT_FOUND:
				return self::entry( 'error', __( 'We could not find that order or return request.', 'dhyan-returns' ) );
			case Notices::EXPIRED:
				return self::entry( 'error', __( 'The form has expired. Please try again.', 'dhyan-returns' ) );
			case Notices::SESSION_ENDED:
				return self::entry( 'info', __( 'You have left the returns page for this order.', 'dhyan-returns' ) );
			case Notices::SUBMITTED:
				return self::entry( 'success', __( 'Thank you. Your return request has been submitted.', 'dhyan-returns' ) );
			case Notices::FAILED:
				return self::entry( 'error', __( 'Something went wrong and nothing was saved. Please try again.', 'dhyan-returns' ) );
			case Notices::CANCELLED:
				return self::entry( 'success', __( 'Your return request has been cancelled.', 'dhyan-returns' ) );
			case Notices::NOT_CANCELLABLE:
				return self::entry( 'error', __( 'This return request can no longer be cancelled.', 'dhyan-returns' ) );
			default:
				return null;
		}
	}

	/**
	 * Message for a request-form error.
	 *
	 * @param string $code RequestValidator error code.
	 */
	public static function error( string $code ): string {
		switch ( $code ) {
			case RequestValidator::ERROR_ORDER_NOT_ELIGIBLE:
				return __( 'This order can no longer be returned.', 'dhyan-returns' );
			case RequestValidator::ERROR_NO_ITEMS:
				return __( 'Enter a quantity for at least one item.', 'dhyan-returns' );
			case RequestValidator::ERROR_ITEM_NOT_IN_ORDER:
			case RequestValidator::ERROR_DUPLICATE_ITEM:
				return __( 'One of the items is not part of this order.', 'dhyan-returns' );
			case RequestValidator::ERROR_NOT_RETURNABLE:
				return __( 'This item cannot be returned.', 'dhyan-returns' );
			case RequestValidator::ERROR_QTY_INVALID:
				return __( 'Enter a whole number.', 'dhyan-returns' );
			case RequestValidator::ERROR_QTY_TOO_HIGH:
				return __( 'This is more than you can return for this item.', 'dhyan-returns' );
			case RequestValidator::ERROR_REASON_INVALID:
				return __( 'Choose a reason for this item.', 'dhyan-returns' );
			case RequestValidator::ERROR_COMMENT_TOO_LONG:
				return __( 'The comment is too long (1000 characters at most).', 'dhyan-returns' );
			case RequestValidator::ERROR_RESOLUTION_INVALID:
				return __( 'Choose what you would like instead.', 'dhyan-returns' );
			case RequestValidator::ERROR_BUSY:
				return __( 'We are still saving another request for this order. Please try again in a moment.', 'dhyan-returns' );
			default:
				return self::extension_messages()[ $code ] ?? __( 'Please check the form and try again.', 'dhyan-returns' );
		}
	}

	/**
	 * Error codes and customer-facing messages registered by extensions
	 * (`dhyan_returns_error_messages`), validated by
	 * Notices::extension_messages(): they never replace the plugin's own.
	 *
	 * @since 1.1.0
	 *
	 * @return array<string, string> Code ⇒ message.
	 */
	public static function extension_messages(): array {
		/**
		 * Filters the error codes extensions add to the return request form,
		 * with the message the customer sees for each.
		 *
		 * Add `code => message` pairs. A code is 3 to 40 characters of a–z,
		 * 0–9 and "_" and can never replace one of the plugin's own codes;
		 * the message is plain text (escaped when printed). Registered codes
		 * may be returned by `dhyan_returns_submission_errors`.
		 *
		 * @since 1.1.0
		 *
		 * @param array<string, string> $messages Code ⇒ message (empty).
		 */
		return Notices::extension_messages( apply_filters( 'dhyan_returns_error_messages', array() ) );
	}

	/**
	 * Every error code the portal may show: the plugin's own and the
	 * registered ones.
	 *
	 * @since 1.1.0
	 *
	 * @return string[]
	 */
	public static function error_codes(): array {
		return array_merge( RequestValidator::codes(), array_keys( self::extension_messages() ) );
	}

	/**
	 * A notice entry.
	 *
	 * @param string $type Type.
	 * @param string $text Text.
	 * @return array{type: string, text: string}
	 */
	private static function entry( string $type, string $text ): array {
		return array(
			'type' => $type,
			'text' => $text,
		);
	}
}
