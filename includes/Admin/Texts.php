<?php
/**
 * Texts of the admin screens.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Admin;

use DateTimeImmutable;
use DhyanSoftware\Returns\Domain\Actor;
use DhyanSoftware\Returns\Domain\RequestType;
use DhyanSoftware\Returns\Domain\ReturnRequest;
use DhyanSoftware\Returns\Requests\ActionError;

defined( 'ABSPATH' ) || exit;

/**
 * Fixed, translatable texts for codes. Status and resolution labels come
 * from `Portal\Labels` so customers and merchants see the same words.
 */
final class Texts {

	/** Shown in a table cell that has no value (for example no reason on a withdrawal item). */
	public const NONE = '—';

	/**
	 * The Reason cell of an item on the request screen: the label of a
	 * configured reason, the stored code when the reason was removed from the
	 * settings (or imported), and Texts::NONE when no reason was given
	 * (withdrawal items, M10). Pure: no WordPress calls.
	 *
	 * @param string                $code   Stored reason code.
	 * @param array<string, string> $labels Reason code => label from the settings.
	 */
	public static function reason( string $code, array $labels ): string {
		if ( '' === trim( $code ) ) {
			return self::NONE;
		}

		$label = $labels[ $code ] ?? $code;

		return '' === trim( $label ) ? self::NONE : $label;
	}

	/**
	 * A UTC date in the site's date and time format and timezone (used by
	 * the list and the order screen panel; kept here so screens without
	 * WP_List_Table can use it).
	 *
	 * @param DateTimeImmutable $date Date (UTC).
	 */
	public static function date_time( DateTimeImmutable $date ): string {
		/* translators: 1: date, 2: time. */
		$format = sprintf( _x( '%1$s %2$s', 'date and time', 'dhyan-returns' ), (string) get_option( 'date_format' ), (string) get_option( 'time_format' ) );

		return (string) wp_date( $format, $date->getTimestamp() );
	}

	/**
	 * Label of a request type.
	 *
	 * @param string $type RequestType value.
	 */
	public static function type( string $type ): string {
		switch ( $type ) {
			case RequestType::POLICY_RETURN:
				return __( 'Return', 'dhyan-returns' );
			case RequestType::WITHDRAWAL:
				return __( 'Withdrawal', 'dhyan-returns' );
			case RequestType::REFUND_ONLY:
				return __( 'Refund only', 'dhyan-returns' );
			default:
				return __( 'Unknown', 'dhyan-returns' );
		}
	}

	/**
	 * Label of a request source.
	 *
	 * @param string $source ReturnRequest::SOURCE_* value.
	 */
	public static function source( string $source ): string {
		switch ( $source ) {
			case ReturnRequest::SOURCE_ACCOUNT:
				return __( 'Customer account', 'dhyan-returns' );
			case ReturnRequest::SOURCE_GUEST:
				return __( 'Guest returns page', 'dhyan-returns' );
			case ReturnRequest::SOURCE_ADMIN:
				return __( 'Store admin', 'dhyan-returns' );
			case ReturnRequest::SOURCE_WITHDRAWAL:
				return __( 'Order withdrawal', 'dhyan-returns' );
			case ReturnRequest::SOURCE_IMPORT:
				return __( 'Imported', 'dhyan-returns' );
			default:
				return __( 'Unknown', 'dhyan-returns' );
		}
	}

	/**
	 * Label of an event actor type.
	 *
	 * @param string $actor Actor value.
	 */
	public static function actor( string $actor ): string {
		switch ( $actor ) {
			case Actor::CUSTOMER:
				return __( 'Customer', 'dhyan-returns' );
			case Actor::MERCHANT:
				return __( 'Store', 'dhyan-returns' );
			default:
				return __( 'System', 'dhyan-returns' );
		}
	}

	/**
	 * Text of a notice code (the codes are allow-listed by Notices::parse()).
	 *
	 * @param string $code Notice code.
	 */
	public static function notice( string $code ): string {
		switch ( $code ) {
			case Notices::APPROVED:
				return __( 'Return request approved. The customer is emailed the return instructions.', 'dhyan-returns' );
			case Notices::REJECTED:
				return __( 'Return request rejected. The customer is emailed the reason.', 'dhyan-returns' );
			case Notices::RECEIVED:
				return __( 'Returned items marked as received.', 'dhyan-returns' );
			case Notices::COMPLETED:
				return __( 'Return request completed.', 'dhyan-returns' );
			case Notices::RESOLUTION_CHANGED:
				return __( 'Outcome changed.', 'dhyan-returns' );
			case Notices::REFUNDED:
				return __( 'Refund created in WooCommerce and the return request completed.', 'dhyan-returns' );
			case Notices::REFUND_EXISTING:
				return __( 'This request was already refunded. Nothing was refunded again.', 'dhyan-returns' );
			case Notices::CREDITED:
				return __( 'Store credit coupon issued and emailed to the customer. The return request is completed.', 'dhyan-returns' );
			case Notices::CREDIT_EXISTING:
				return __( 'Store credit was already issued for this request. No second coupon was created.', 'dhyan-returns' );
			case Notices::LABEL_ATTACHED:
				return __( 'Return label or instructions file attached. The customer can download it from the request page while the request is approved or received.', 'dhyan-returns' );
			case Notices::LABEL_REMOVED:
				return __( 'Return label or instructions file removed.', 'dhyan-returns' );
			case Notices::CREDIT_RECORDED:
				return __( 'Store credit recorded and the return request completed.', 'dhyan-returns' );
			case Notices::WITHDRAWAL_RECORDED:
				return __( 'Withdrawal request recorded. Nothing was sent to the customer yet: they are emailed when you approve, reject or settle the request.', 'dhyan-returns' );
			case Notices::REFUND_FAILED:
				return __( 'WooCommerce did not create the refund (for example, the payment gateway declined it). Nothing was refunded or recorded. Check the order notes, then try again.', 'dhyan-returns' );
			case Notices::CREDIT_FAILED:
				return __( 'The store credit coupon could not be saved. Nothing was issued. Please try again.', 'dhyan-returns' );
			case Notices::REFUND_RECORD_FAILED:
				return __( 'The refund was created in WooCommerce but the return request could not be updated. Open the request again and repeat the action: it will not refund twice.', 'dhyan-returns' );
			case Notices::CREDIT_RECORD_FAILED:
				return __( 'The store credit coupon was created in WooCommerce but the return request could not be updated. Open the request again and repeat the action: it will not create a second coupon.', 'dhyan-returns' );
			case Notices::NOT_CONFIRMED:
				return __( 'Tick the confirmation box to move money. Nothing was changed.', 'dhyan-returns' );
			case Notices::FAILED:
				return __( 'Something went wrong and nothing was saved. Please try again.', 'dhyan-returns' );
			default:
				return self::error( $code );
		}
	}

	/**
	 * Text of an ActionError code.
	 *
	 * @param string $code Code.
	 */
	public static function error( string $code ): string {
		switch ( $code ) {
			case ActionError::BUSY:
				return __( 'Another action on this order is still running. Please try again in a moment.', 'dhyan-returns' );
			case ActionError::NOT_FOUND:
				return __( 'That return request does not exist.', 'dhyan-returns' );
			case ActionError::INVALID_TRANSITION:
				return __( 'This action is not possible in the request\'s current status. Nothing was changed.', 'dhyan-returns' );
			case ActionError::CHANGED:
				return __( 'The request was changed by someone else at the same time. Nothing was changed; check the request and try again.', 'dhyan-returns' );
			case ActionError::REASON_REQUIRED:
				return __( 'Enter a reason for the customer.', 'dhyan-returns' );
			case ActionError::TEXT_TOO_LONG:
				return __( 'The text is too long (2000 characters at most).', 'dhyan-returns' );
			case ActionError::RESOLUTION_PENDING:
				return __( 'Refund or issue the store credit first; the request is completed with it.', 'dhyan-returns' );
			case ActionError::RESOLUTION_MISMATCH:
				return __( 'This action does not match the request\'s outcome. Change the outcome first.', 'dhyan-returns' );
			case ActionError::RESOLUTION_INVALID:
				return __( 'Choose a different outcome.', 'dhyan-returns' );
			case ActionError::ALREADY_RESOLVED:
				return __( 'A refund or store credit is already recorded for this request.', 'dhyan-returns' );
			case ActionError::STATUS_INVALID:
				return __( 'Money can move only after the request is approved.', 'dhyan-returns' );
			case ActionError::ORDER_MISSING:
				return __( 'The order of this request no longer exists.', 'dhyan-returns' );
			case ActionError::LINE_INVALID:
				return __( 'One of the lines is not part of this request.', 'dhyan-returns' );
			case ActionError::QTY_INVALID:
				return __( 'Enter a whole number up to the quantity that can be refunded.', 'dhyan-returns' );
			case ActionError::AMOUNT_INVALID:
				return __( 'Enter an amount up to the amount that can be refunded (numbers only, for example 12.50).', 'dhyan-returns' );
			case ActionError::TAX_INVALID:
				return __( 'Enter a tax amount up to the tax that can be refunded (numbers only).', 'dhyan-returns' );
			case ActionError::SHIPPING_INVALID:
				return __( 'Enter a shipping amount up to the shipping that can be refunded (numbers only).', 'dhyan-returns' );
			case ActionError::NO_LINES:
				return __( 'Enter a quantity for at least one item.', 'dhyan-returns' );
			case ActionError::TOTAL_INVALID:
				return __( 'The refund total must be more than 0 and not more than the order can still refund.', 'dhyan-returns' );
			case ActionError::CREDIT_AMOUNT_INVALID:
				return __( 'Enter a store credit amount more than 0 and up to the value of the returned items (numbers only).', 'dhyan-returns' );
			case ActionError::NO_BILLING_EMAIL:
				return __( 'The order has no billing email, so a store credit coupon cannot be restricted to the customer.', 'dhyan-returns' );
			case ActionError::WITHDRAWAL_MISSING:
				return __( 'This order has no WooCommerce order withdrawal request.', 'dhyan-returns' );
			case ActionError::WITHDRAWAL_EXISTS:
				return __( 'This order\'s withdrawal request is already recorded. Nothing was changed.', 'dhyan-returns' );
			case ActionError::INFORMED_DATE_INVALID:
				return __( 'Enter the date you were informed: not after today and not before the order date.', 'dhyan-returns' );
			case ActionError::WITHDRAWAL_ITEM_INVALID:
				return __( 'One of the items is not part of this order.', 'dhyan-returns' );
			case ActionError::LABEL_MISSING:
				return __( 'Choose a file to attach.', 'dhyan-returns' );
			case ActionError::LABEL_TOO_LARGE:
				return __( 'The file is too large.', 'dhyan-returns' );
			case ActionError::LABEL_TYPE_INVALID:
				return __( 'Attach a PDF, PNG or JPEG file.', 'dhyan-returns' );
			case ActionError::LABEL_CHECK_UNAVAILABLE:
				return __( 'Files cannot be attached on this server: PHP\'s fileinfo extension, which checks the type of an uploaded file, is not enabled. Ask your hosting provider to enable it.', 'dhyan-returns' );
			case ActionError::LABEL_STATUS_INVALID:
				return __( 'A file can be attached only while the request is requested, approved or received.', 'dhyan-returns' );
			case ActionError::LABEL_STORE_FAILED:
				return __( 'The file could not be saved. Check that the uploads folder is writable, then try again.', 'dhyan-returns' );
			case ActionError::LABEL_NOT_FOUND:
				return __( 'This request has no return label or instructions file.', 'dhyan-returns' );
			case ActionError::WITHDRAWAL_QTY_INVALID:
				return __( 'Enter a whole number up to the quantity that is still left in the order.', 'dhyan-returns' );
			default:
				return __( 'The action could not be completed. Nothing was changed.', 'dhyan-returns' );
		}
	}
}
