<?php
/**
 * Rules of the WooCommerce order withdrawal companion, as pure functions.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Integrations;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use DhyanSoftware\Returns\Domain\Resolution;
use DhyanSoftware\Returns\Eligibility\EligibilityResult;
use DhyanSoftware\Returns\Requests\ActionError;

defined( 'ABSPATH' ) || exit;

/**
 * Plain PHP (no WordPress calls), unit-tested:
 *
 * - `state()`: which part of the companion is shown, from what was detected
 *   in WooCommerce (`CoreWithdrawal` collects the facts);
 * - `parse_date()`, `informed_date_ok()`, `reimburse_by()`: the date the
 *   merchant was informed and the "reimburse by" date (14 days later; shown
 *   as guidance only, the plugin never enforces it);
 * - `parse_lines()` and `validate()`: the items the merchant records.
 *
 * A withdrawal is never limited by the store's return policy (window,
 * order status, final sale, allowed outcomes); only the quantities that are
 * still left in the order apply (EligibilityRules with
 * `RequestType::WITHDRAWAL`).
 */
final class WithdrawalRules {

	/** WooCommerce has no order withdrawal feature (before 11.1): the companion is hidden. */
	public const STATE_ABSENT = 'absent';

	/** The feature's code exists but no longer looks as expected: hidden, logged once. */
	public const STATE_CHANGED = 'changed';

	/** The feature exists and is turned off: the list explains how to turn it on. */
	public const STATE_DISABLED = 'disabled';

	/** The feature exists and is turned on. */
	public const STATE_ENABLED = 'enabled';

	/** Days from the date the merchant was informed to the "reimburse by" date. */
	public const REIMBURSE_DAYS = 14;

	/** Highest quantity accepted per line (the order caps it far lower). */
	private const MAX_QTY = 999999;

	/**
	 * The companion's state from the detected facts.
	 *
	 * @param bool        $controller_exists Whether WooCommerce's withdrawal controller class exists.
	 * @param bool        $processor_exists  Whether WooCommerce's withdrawal form processor class exists.
	 * @param string|null $meta_key          The processor's meta key constant (null when missing).
	 * @param string|null $meta_value        The processor's meta value constant (null when missing).
	 * @param bool        $enabled           Whether the `order_withdrawal` feature is turned on.
	 */
	public static function state( bool $controller_exists, bool $processor_exists, ?string $meta_key, ?string $meta_value, bool $enabled ): string {
		if ( ! $controller_exists && ! $processor_exists ) {
			return self::STATE_ABSENT;
		}

		if ( ! $controller_exists || ! $processor_exists || CoreWithdrawal::META_KEY !== $meta_key || CoreWithdrawal::META_VALUE !== $meta_value ) {
			return self::STATE_CHANGED;
		}

		return $enabled ? self::STATE_ENABLED : self::STATE_DISABLED;
	}

	/**
	 * Whether a state shows the companion (list, form, order panel hint).
	 *
	 * @param string $state A STATE_* value.
	 */
	public static function is_shown( string $state ): bool {
		return self::STATE_ENABLED === $state || self::STATE_DISABLED === $state;
	}

	/**
	 * A date typed as `YYYY-MM-DD` (the HTML date field), as midnight in the
	 * given timezone; null when it is not a real calendar date.
	 *
	 * @param string       $value    Value.
	 * @param DateTimeZone $timezone Site timezone.
	 */
	public static function parse_date( string $value, DateTimeZone $timezone ): ?DateTimeImmutable {
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})\z/', $value, $match ) ) {
			return null;
		}

		$year  = (int) $match[1];
		$month = (int) $match[2];
		$day   = (int) $match[3];
		if ( $year < 1970 || ! checkdate( $month, $day, $year ) ) {
			return null;
		}

		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $value, $timezone );

		return false === $date ? null : $date;
	}

	/**
	 * Whether the informed date is possible: not before the day the order
	 * was placed and not after today (both in the site timezone).
	 *
	 * @param DateTimeImmutable      $informed      Informed date (midnight, site timezone).
	 * @param DateTimeImmutable|null $order_created When the order was placed (any timezone; null = unknown).
	 * @param DateTimeImmutable      $now           Now (any timezone).
	 */
	public static function informed_date_ok( DateTimeImmutable $informed, ?DateTimeImmutable $order_created, DateTimeImmutable $now ): bool {
		$timezone = $informed->getTimezone();
		$day      = $informed->format( 'Y-m-d' );

		if ( $day > $now->setTimezone( $timezone )->format( 'Y-m-d' ) ) {
			return false;
		}

		return null === $order_created || $day >= $order_created->setTimezone( $timezone )->format( 'Y-m-d' );
	}

	/**
	 * The "reimburse by" date: the end (23:59:59) of the 14th calendar day
	 * after the informed date, in the informed date's timezone. Calendar days,
	 * so a change to or from summer time does not move it.
	 *
	 * @param DateTimeImmutable $informed Informed date (site timezone).
	 */
	public static function reimburse_by( DateTimeImmutable $informed ): DateTimeImmutable {
		return $informed
			->setTime( 0, 0, 0 )
			->add( new DateInterval( 'P' . self::REIMBURSE_DAYS . 'D' ) )
			->setTime( 23, 59, 59 );
	}

	/**
	 * The posted quantities (`qty[<order item ID>]`): lines with a quantity
	 * above 0, keyed by order item ID. A malformed key or quantity is an error
	 * (with the item ID only when the key is a valid ID; validate() then drops
	 * IDs that are not in the order).
	 *
	 * @param mixed $raw Posted `qty` value.
	 * @return array{lines: array<int, int>, errors: array<int, array{code: string, item_id: int}>}
	 */
	public static function parse_lines( $raw ): array {
		$lines  = array();
		$errors = array();

		if ( ! is_array( $raw ) ) {
			return array(
				'lines'  => $lines,
				'errors' => $errors,
			);
		}

		foreach ( array_slice( $raw, 0, 500, true ) as $key => $value ) {
			$item_id = is_int( $key ) || 1 === preg_match( '/^[1-9]\d{0,18}\z/', $key ) ? (int) $key : 0;
			if ( $item_id < 1 ) {
				$errors[] = self::error( ActionError::WITHDRAWAL_ITEM_INVALID );
				continue;
			}

			$value = is_scalar( $value ) ? trim( (string) $value ) : 'x';
			if ( '' === $value ) {
				continue;
			}
			if ( 1 !== preg_match( '/^\d{1,6}\z/', $value ) || (int) $value > self::MAX_QTY ) {
				$errors[] = self::error( ActionError::WITHDRAWAL_QTY_INVALID, $item_id );
				continue;
			}

			$qty = (int) $value;
			if ( $qty > 0 ) {
				$lines[ $item_id ] = $qty;
			}
		}

		return array(
			'lines'  => $lines,
			'errors' => $errors,
		);
	}

	/**
	 * Check the recorded items and outcome; an empty result means valid.
	 *
	 * Line errors carry the order item ID only when the item is in the order.
	 *
	 * @param EligibilityResult $result     Eligibility of the order now, for RequestType::WITHDRAWAL.
	 * @param array<int, int>   $lines      Quantities by order item ID (all above 0).
	 * @param string            $resolution Outcome the merchant chose.
	 * @return array<int, array{code: string, item_id: int}>
	 */
	public static function validate( EligibilityResult $result, array $lines, string $resolution ): array {
		$errors = array();

		if ( ! Resolution::is_valid( $resolution ) ) {
			$errors[] = self::error( ActionError::RESOLUTION_INVALID );
		}

		if ( array() === $lines ) {
			$errors[] = self::error( ActionError::NO_LINES );
			return $errors;
		}

		foreach ( $lines as $item_id => $qty ) {
			$item_id = (int) $item_id;
			$item    = $item_id > 0 ? $result->get_item( $item_id ) : null;
			if ( null === $item ) {
				$errors[] = self::error( ActionError::WITHDRAWAL_ITEM_INVALID );
				continue;
			}

			if ( ! $item->is_eligible() || $qty < 1 || $qty > $result->get_returnable_qty( $item_id ) ) {
				$errors[] = self::error( ActionError::WITHDRAWAL_QTY_INVALID, $item_id );
			}
		}

		return $errors;
	}

	/**
	 * One error entry.
	 *
	 * @param string $code    ActionError code.
	 * @param int    $item_id Order item ID (0 = the whole form).
	 * @return array{code: string, item_id: int}
	 */
	private static function error( string $code, int $item_id = 0 ): array {
		return array(
			'code'    => $code,
			'item_id' => $item_id,
		);
	}
}
