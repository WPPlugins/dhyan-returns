<?php
/**
 * Rules of the opt-in retention job.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Privacy;

use DateInterval;
use DateTimeImmutable;

defined( 'ABSPATH' ) || exit;

/**
 * Plain PHP (no WordPress), unit-tested.
 *
 * "Closed" means rejected, cancelled or completed (Domain\Status::is_final())
 * with `closed_at` older than the number of days the merchant set; requests
 * that carry the anonymised marker are skipped. At most BATCH_SIZE requests
 * are handled per run; a full batch asks for one follow-up run that starts
 * after the last request ID handled, so a request that cannot be anonymised
 * (lock busy, write failed) is retried on the next day instead of looping.
 */
final class RetentionRules {

	/** Requests per run. */
	public const BATCH_SIZE = 50;

	/** Smallest number of days when retention is on. */
	public const MIN_DAYS = 30;

	/** Largest number of days (10 years). */
	public const MAX_DAYS = 3650;

	/** Used tokens older than this many seconds are deleted (one day). */
	public const USED_TOKEN_AGE = 86400;

	/**
	 * Whether retention is on for a setting value (0 = off).
	 *
	 * @param int $days Setting value.
	 */
	public static function is_enabled( int $days ): bool {
		return $days >= self::MIN_DAYS && $days <= self::MAX_DAYS;
	}

	/**
	 * The setting value to store: 0 (off) for an empty, zero, negative or
	 * unreadable value; at least MIN_DAYS and at most MAX_DAYS otherwise.
	 *
	 * @param mixed $raw Raw value.
	 */
	public static function sanitize_days( $raw ): int {
		if ( is_string( $raw ) ) {
			$raw = trim( $raw );
			if ( 1 !== preg_match( '/^\d{1,18}\z/', $raw ) ) {
				return 0;
			}
			$raw = (int) $raw;
		}

		if ( ! is_int( $raw ) || $raw < 1 ) {
			return 0;
		}

		return max( self::MIN_DAYS, min( self::MAX_DAYS, $raw ) );
	}

	/**
	 * The latest `closed_at` a request may have to be anonymised: requests
	 * closed strictly before this time.
	 *
	 * @param DateTimeImmutable $now  Current time (UTC).
	 * @param int               $days Setting value (must be enabled).
	 * @throws \InvalidArgumentException When retention is off for this value.
	 */
	public static function cutoff( DateTimeImmutable $now, int $days ): DateTimeImmutable {
		if ( ! self::is_enabled( $days ) ) {
			throw new \InvalidArgumentException( 'Retention is off.' );
		}

		return $now->sub( new DateInterval( 'P' . $days . 'D' ) );
	}

	/**
	 * Whether a request is due for anonymisation.
	 *
	 * @param string                 $status     Request status.
	 * @param DateTimeImmutable|null $closed_at  Time it was closed (UTC).
	 * @param bool                   $anonymised Whether it carries the marker.
	 * @param DateTimeImmutable      $cutoff     Result of cutoff().
	 */
	public static function is_due( string $status, ?DateTimeImmutable $closed_at, bool $anonymised, DateTimeImmutable $cutoff ): bool {
		return ! $anonymised
			&& Anonymisation::can_anonymise( $status )
			&& null !== $closed_at
			&& $closed_at < $cutoff;
	}

	/**
	 * Where a follow-up run starts (the last request ID of a full batch), or
	 * 0 when the batch was not full and nothing is left.
	 *
	 * @param int[] $ids Request IDs of this run, in ascending order.
	 */
	public static function follow_up_after( array $ids ): int {
		if ( count( $ids ) < self::BATCH_SIZE ) {
			return 0;
		}

		return max( 0, (int) max( $ids ) );
	}

	/**
	 * The latest `used_at` of a used token that is deleted.
	 *
	 * @param DateTimeImmutable $now Current time (UTC).
	 */
	public static function used_token_cutoff( DateTimeImmutable $now ): DateTimeImmutable {
		return $now->sub( new DateInterval( 'PT' . self::USED_TOKEN_AGE . 'S' ) );
	}
}
