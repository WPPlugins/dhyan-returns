<?php
/**
 * Conversions between database rows and entity values.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Domain;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * Shared, WordPress-free helpers for entity from_row()/to_row().
 *
 * All datetimes are stored as UTC `DATETIME` values in the format below.
 * The `data` columns hold a small JSON object; an empty object is stored as NULL.
 */
final class RowFormat {

	public const DATETIME_FORMAT = 'Y-m-d H:i:s';

	/**
	 * Current time in UTC, truncated to whole seconds (the column precision).
	 */
	public static function now(): DateTimeImmutable {
		return self::parse_datetime( gmdate( self::DATETIME_FORMAT ) );
	}

	/**
	 * Integer column value (missing or NULL becomes 0).
	 *
	 * @param array<string, mixed> $row Row.
	 * @param string               $key Column.
	 * @throws InvalidArgumentException When the value is not an integer.
	 */
	public static function int( array $row, string $key ): int {
		$value = $row[ $key ] ?? 0;
		if ( is_int( $value ) ) {
			return $value;
		}
		if ( is_string( $value ) && 1 === preg_match( '/^-?\d+\z/', $value ) ) {
			return (int) $value;
		}

		throw new InvalidArgumentException( 'Integer column expected.' );
	}

	/**
	 * String column value (NULL becomes an empty string).
	 *
	 * @param array<string, mixed> $row Row.
	 * @param string               $key Column.
	 * @throws InvalidArgumentException When the value is not a string.
	 */
	public static function string( array $row, string $key ): string {
		$value = $row[ $key ] ?? '';
		if ( is_string( $value ) ) {
			return $value;
		}
		if ( is_int( $value ) ) {
			return (string) $value;
		}

		throw new InvalidArgumentException( 'String column expected.' );
	}

	/**
	 * Nullable datetime column value.
	 *
	 * @param array<string, mixed> $row Row.
	 * @param string               $key Column.
	 * @throws InvalidArgumentException When the value is not a datetime.
	 */
	public static function datetime_or_null( array $row, string $key ): ?DateTimeImmutable {
		$value = $row[ $key ] ?? null;
		if ( null === $value || '' === $value ) {
			return null;
		}
		if ( $value instanceof DateTimeInterface ) {
			return DateTimeImmutable::createFromInterface( $value )->setTimezone( new DateTimeZone( 'UTC' ) );
		}
		if ( ! is_string( $value ) ) {
			throw new InvalidArgumentException( 'Datetime column expected.' );
		}

		return self::parse_datetime( $value );
	}

	/**
	 * Required datetime column value.
	 *
	 * @param array<string, mixed> $row Row.
	 * @param string               $key Column.
	 * @throws InvalidArgumentException When the value is missing or not a datetime.
	 */
	public static function datetime( array $row, string $key ): DateTimeImmutable {
		$value = self::datetime_or_null( $row, $key );
		if ( null === $value ) {
			throw new InvalidArgumentException( 'Datetime column is required.' );
		}

		return $value;
	}

	/**
	 * Parse a UTC `Y-m-d H:i:s` string.
	 *
	 * @param string $value Datetime string.
	 * @throws InvalidArgumentException When the string is not a valid datetime.
	 */
	public static function parse_datetime( string $value ): DateTimeImmutable {
		$parsed = DateTimeImmutable::createFromFormat( '!' . self::DATETIME_FORMAT, $value, new DateTimeZone( 'UTC' ) );
		if ( false === $parsed || $parsed->format( self::DATETIME_FORMAT ) !== $value ) {
			throw new InvalidArgumentException( 'Invalid datetime.' );
		}

		return $parsed;
	}

	/**
	 * Format a datetime for a column (converted to UTC).
	 *
	 * @param DateTimeImmutable|null $value Datetime.
	 */
	public static function format_datetime( ?DateTimeImmutable $value ): ?string {
		if ( null === $value ) {
			return null;
		}

		return $value->setTimezone( new DateTimeZone( 'UTC' ) )->format( self::DATETIME_FORMAT );
	}

	/**
	 * Decode a `data` column (JSON object) into an array.
	 *
	 * Unreadable JSON is treated as empty rather than breaking the whole row.
	 *
	 * @param array<string, mixed> $row Row.
	 * @param string               $key Column.
	 * @return array<string, mixed>
	 */
	public static function data( array $row, string $key ): array {
		$value = $row[ $key ] ?? null;
		if ( is_array( $value ) ) {
			return $value;
		}
		if ( ! is_string( $value ) || '' === $value ) {
			return array();
		}

		$decoded = json_decode( $value, true );

		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * Encode a `data` array for its column.
	 *
	 * @param array<string, mixed> $data Data.
	 * @throws InvalidArgumentException When the data cannot be encoded.
	 */
	public static function encode_data( array $data ): ?string {
		if ( array() === $data ) {
			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Domain classes stay WordPress-free for unit tests; invalid UTF-8 is substituted, as wp_json_encode() would sanitise it.
		$json = json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE );
		if ( false === $json ) {
			throw new InvalidArgumentException( 'Data cannot be encoded as JSON.' );
		}

		return $json;
	}
}
