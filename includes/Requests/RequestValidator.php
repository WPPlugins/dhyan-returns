<?php
/**
 * Rules a new return request must pass.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Requests;

use DhyanSoftware\Returns\Domain\Resolution;
use DhyanSoftware\Returns\Domain\ReturnRequest;
use DhyanSoftware\Returns\Eligibility\EligibilityResult;
use DhyanSoftware\Returns\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Pure validation of a new policy return (no WordPress calls, unit-tested).
 *
 * The eligibility result is computed on the server at submit time, so the
 * quantities already in open requests are counted again: a second submit of
 * the same form finds less (or nothing) left to return.
 */
final class RequestValidator {

	public const ERROR_ORDER_NOT_ELIGIBLE = 'order_not_eligible';
	public const ERROR_NO_ITEMS           = 'no_items';
	public const ERROR_ITEM_NOT_IN_ORDER  = 'item_not_in_order';
	public const ERROR_DUPLICATE_ITEM     = 'duplicate_item';
	public const ERROR_NOT_RETURNABLE     = 'not_returnable';
	public const ERROR_QTY_INVALID        = 'qty_invalid';
	public const ERROR_QTY_TOO_HIGH       = 'qty_too_high';
	public const ERROR_REASON_INVALID     = 'reason_invalid';
	public const ERROR_COMMENT_TOO_LONG   = 'comment_too_long';
	public const ERROR_RESOLUTION_INVALID = 'resolution_invalid';
	public const ERROR_SOURCE_INVALID     = 'source_invalid';
	/** Another request for the same order is being stored right now (per-order lock not granted). */
	public const ERROR_BUSY = 'busy';

	public const MAX_COMMENT_LENGTH = 1000;

	/**
	 * Every error code.
	 *
	 * @return string[]
	 */
	public static function codes(): array {
		return array(
			self::ERROR_ORDER_NOT_ELIGIBLE,
			self::ERROR_NO_ITEMS,
			self::ERROR_ITEM_NOT_IN_ORDER,
			self::ERROR_DUPLICATE_ITEM,
			self::ERROR_NOT_RETURNABLE,
			self::ERROR_QTY_INVALID,
			self::ERROR_QTY_TOO_HIGH,
			self::ERROR_REASON_INVALID,
			self::ERROR_COMMENT_TOO_LONG,
			self::ERROR_RESOLUTION_INVALID,
			self::ERROR_SOURCE_INVALID,
			self::ERROR_BUSY,
		);
	}

	/**
	 * Check a request; an empty result means it is valid.
	 *
	 * Line errors carry the order item ID only when that item belongs to the
	 * order (an unknown ID is reported with item ID 0, so it is never echoed).
	 *
	 * @param EligibilityResult                                                                     $result            Eligibility of the order now (POLICY_RETURN).
	 * @param array<int, array{order_item_id: int, qty: int, reason_code: string, comment: string}> $lines            Requested lines.
	 * @param string                                                                                $resolution        Chosen resolution.
	 * @param string                                                                                $source            ReturnRequest::SOURCE_ACCOUNT or SOURCE_GUEST.
	 * @param int                                                                                   $customer_id       Customer ID to store (0 for a guest).
	 * @param int                                                                                   $order_customer_id The order's customer ID.
	 * @param int                                                                                   $current_user_id   Logged-in user ID (0 when logged out).
	 * @param Settings                                                                              $settings          Current settings.
	 * @return array<int, array{code: string, item_id: int}>
	 */
	public function validate(
		EligibilityResult $result,
		array $lines,
		string $resolution,
		string $source,
		int $customer_id,
		int $order_customer_id,
		int $current_user_id,
		Settings $settings
	): array {
		$errors = array();

		if ( ! self::source_ok( $source, $customer_id, $order_customer_id, $current_user_id ) ) {
			$errors[] = self::error( self::ERROR_SOURCE_INVALID );
		}

		if ( ! $result->is_order_eligible() ) {
			$errors[] = self::error( self::ERROR_ORDER_NOT_ELIGIBLE );
			return $errors;
		}

		if ( ! Resolution::is_valid( $resolution ) || ! in_array( $resolution, $settings->get_allowed_resolutions(), true ) ) {
			$errors[] = self::error( self::ERROR_RESOLUTION_INVALID );
		}

		if ( array() === $lines ) {
			$errors[] = self::error( self::ERROR_NO_ITEMS );
			return $errors;
		}

		$reason_codes = array_column( $settings->get_reasons(), 'code' );
		$seen         = array();

		foreach ( $lines as $line ) {
			$item_id = (int) $line['order_item_id'];
			$item    = $item_id > 0 ? $result->get_item( $item_id ) : null;

			if ( null === $item ) {
				$errors[] = self::error( self::ERROR_ITEM_NOT_IN_ORDER );
				continue;
			}

			if ( isset( $seen[ $item_id ] ) ) {
				$errors[] = self::error( self::ERROR_DUPLICATE_ITEM, $item_id );
				continue;
			}
			$seen[ $item_id ] = true;

			$qty = (int) $line['qty'];
			if ( ! $item->is_eligible() ) {
				$errors[] = self::error( self::ERROR_NOT_RETURNABLE, $item_id );
			} elseif ( $qty < 1 ) {
				$errors[] = self::error( self::ERROR_QTY_INVALID, $item_id );
			} elseif ( $qty > $result->get_returnable_qty( $item_id ) ) {
				$errors[] = self::error( self::ERROR_QTY_TOO_HIGH, $item_id );
			}

			if ( ! in_array( (string) $line['reason_code'], $reason_codes, true ) ) {
				$errors[] = self::error( self::ERROR_REASON_INVALID, $item_id );
			}

			if ( mb_strlen( (string) $line['comment'], 'UTF-8' ) > self::MAX_COMMENT_LENGTH ) {
				$errors[] = self::error( self::ERROR_COMMENT_TOO_LONG, $item_id );
			}
		}

		return $errors;
	}

	/**
	 * Whether the source and customer ID agree with the order and the visitor.
	 *
	 * @param string $source            Source.
	 * @param int    $customer_id       Customer ID to store.
	 * @param int    $order_customer_id The order's customer ID.
	 * @param int    $current_user_id   Logged-in user ID.
	 */
	public static function source_ok( string $source, int $customer_id, int $order_customer_id, int $current_user_id ): bool {
		if ( ReturnRequest::SOURCE_ACCOUNT === $source ) {
			return $customer_id > 0 && $customer_id === $order_customer_id && $customer_id === $current_user_id;
		}

		return ReturnRequest::SOURCE_GUEST === $source && 0 === $customer_id;
	}

	/**
	 * One error entry.
	 *
	 * @param string $code    Error code.
	 * @param int    $item_id Order item ID (0 for the whole request).
	 * @return array{code: string, item_id: int}
	 */
	private static function error( string $code, int $item_id = 0 ): array {
		return array(
			'code'    => $code,
			'item_id' => $item_id,
		);
	}
}
