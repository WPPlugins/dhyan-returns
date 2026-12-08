<?php
/**
 * Notice codes of the admin screens (pure).
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Admin;

use DhyanSoftware\Returns\Requests\ActionError;
use DhyanSoftware\Returns\Resolution\CreditOutcome;
use DhyanSoftware\Returns\Resolution\RefundOutcome;

defined( 'ABSPATH' ) || exit;

/**
 * After every merchant action the handler redirects to the request screen
 * with one notice code (and, for form errors, `code.orderItemId` pairs).
 * Only codes listed here are ever turned into text; anything else in the
 * URL is ignored. Request input never travels in the URL.
 *
 * Plain PHP (no WordPress calls), so it is unit-tested without WordPress.
 */
final class Notices {

	public const QUERY_ARG = 'dhyan_returns_notice';

	public const ERRORS_QUERY_ARG = 'dhyan_returns_errors';

	public const APPROVED           = 'approved';
	public const REJECTED           = 'rejected';
	public const RECEIVED           = 'received';
	public const COMPLETED          = 'completed';
	public const RESOLUTION_CHANGED = 'resolution_changed';
	public const REFUNDED           = 'refunded';
	public const REFUND_EXISTING    = 'refund_existing';
	public const CREDITED           = 'credited';
	public const CREDIT_EXISTING    = 'credit_existing';

	/** A return label / instructions file was attached or replaced (M15). */
	public const LABEL_ATTACHED = 'label_attached';

	/** The return label / instructions file was removed (M15). */
	public const LABEL_REMOVED = 'label_removed';

	/** A store credit an extension recorded instead of a coupon (since 1.1.0). */
	public const CREDIT_RECORDED = 'credit_recorded';

	/** A WooCommerce order withdrawal request was recorded as a request (M10). */
	public const WITHDRAWAL_RECORDED = 'withdrawal_recorded';

	/** WooCommerce (or the gateway) refused the refund; nothing was recorded. */
	public const REFUND_FAILED = RefundOutcome::ERROR_REFUND_FAILED;

	/** The coupon could not be saved; nothing was recorded. */
	public const CREDIT_FAILED = CreditOutcome::ERROR_CREDIT_FAILED;

	/** WooCommerce refunded, but our event was not stored (retry repairs it). */
	public const REFUND_RECORD_FAILED = 'refund_record_failed';

	/** The coupon was saved, but our event was not stored (retry repairs it). */
	public const CREDIT_RECORD_FAILED = 'credit_record_failed';

	/** The confirmation box of a money form was not ticked. */
	public const NOT_CONFIRMED = 'not_confirmed';

	/** Storage failed and was rolled back. */
	public const FAILED = 'failed';

	/** Most field errors carried in one URL. */
	public const MAX_ERRORS = 50;

	/**
	 * Codes of successful actions.
	 *
	 * @return string[]
	 */
	public static function success_codes(): array {
		return array(
			self::APPROVED,
			self::REJECTED,
			self::RECEIVED,
			self::COMPLETED,
			self::RESOLUTION_CHANGED,
			self::REFUNDED,
			self::REFUND_EXISTING,
			self::CREDITED,
			self::CREDIT_EXISTING,
			self::CREDIT_RECORDED,
			self::WITHDRAWAL_RECORDED,
			self::LABEL_ATTACHED,
			self::LABEL_REMOVED,
		);
	}

	/**
	 * Codes of refused or failed actions.
	 *
	 * @return string[]
	 */
	public static function error_codes(): array {
		return array_merge(
			ActionError::codes(),
			array(
				self::REFUND_FAILED,
				self::CREDIT_FAILED,
				self::REFUND_RECORD_FAILED,
				self::CREDIT_RECORD_FAILED,
				self::NOT_CONFIRMED,
				self::FAILED,
			)
		);
	}

	/**
	 * Every code that may be shown.
	 *
	 * @return string[]
	 */
	public static function codes(): array {
		return array_merge( self::success_codes(), self::error_codes() );
	}

	/**
	 * The code when it is allow-listed, else ''.
	 *
	 * @param mixed $raw Value from the URL.
	 */
	public static function parse( $raw ): string {
		return is_string( $raw ) && in_array( $raw, self::codes(), true ) ? $raw : '';
	}

	/**
	 * Whether a code reports a refusal or failure.
	 *
	 * @param string $code Code.
	 */
	public static function is_error( string $code ): bool {
		return in_array( $code, self::error_codes(), true );
	}

	/**
	 * Field errors as `code[.itemId],…` (ActionError codes only, duplicates dropped).
	 *
	 * @param array<int, array{code: string, item_id: int}> $errors Errors.
	 */
	public static function encode_errors( array $errors ): string {
		$parts = array();
		foreach ( $errors as $error ) {
			if ( ! in_array( $error['code'], ActionError::codes(), true ) ) {
				continue;
			}
			$part           = $error['code'] . ( $error['item_id'] > 0 ? '.' . $error['item_id'] : '' );
			$parts[ $part ] = $part;
		}

		return implode( ',', array_slice( array_values( $parts ), 0, self::MAX_ERRORS ) );
	}

	/**
	 * Field errors from the URL: allow-listed codes; an item ID is kept only
	 * when it is one of the lines on the form (otherwise 0).
	 *
	 * @param mixed $raw      Value from the URL.
	 * @param int[] $item_ids Order item IDs shown on the form.
	 * @return array<int, array{code: string, item_id: int}>
	 */
	public static function decode_errors( $raw, array $item_ids ): array {
		if ( ! is_string( $raw ) || '' === $raw || strlen( $raw ) > 2000 ) {
			return array();
		}

		$errors = array();
		$seen   = array();
		foreach ( array_slice( explode( ',', $raw ), 0, self::MAX_ERRORS ) as $part ) {
			if ( 1 !== preg_match( '/^([a-z_]{1,40})(?:\.([1-9]\d{0,18}))?\z/', $part, $match ) ) {
				continue;
			}
			if ( ! in_array( $match[1], ActionError::codes(), true ) ) {
				continue;
			}

			$item_id = isset( $match[2] ) ? (int) $match[2] : 0;
			$item_id = in_array( $item_id, $item_ids, true ) ? $item_id : 0;
			$key     = $match[1] . '.' . $item_id;
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$errors[]     = array(
				'code'    => $match[1],
				'item_id' => $item_id,
			);
		}

		return $errors;
	}
}
