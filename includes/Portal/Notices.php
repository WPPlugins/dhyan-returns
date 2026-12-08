<?php
/**
 * Notice and error codes carried in portal redirects.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Portal;

use DhyanSoftware\Returns\Requests\RequestValidator;

defined( 'ABSPATH' ) || exit;

/**
 * After a POST the handlers redirect with `dhyan_returns_notice=<code>` and,
 * for a refused request form, `dhyan_returns_errors=<code>[.<item ID>],…`.
 * Only codes from the allow-lists below are read back; nothing a visitor
 * typed is ever put in a URL. Pure PHP (unit-tested); the texts are in `Labels`.
 */
final class Notices {

	public const QUERY_ARG        = 'dhyan_returns_notice';
	public const ERRORS_QUERY_ARG = 'dhyan_returns_errors';

	/**
	 * ID of the error summary (`tabindex="-1"`): redirects after field errors
	 * end in `#` + this ID, so the browser moves focus and the screen reader
	 * to the summary without JavaScript (M13-lite).
	 */
	public const SUMMARY_ID = 'dhyan-returns-error-summary';

	/** Lookup answered: one message for "sent" and "no match". */
	public const LINK_SENT = 'link_sent';
	/** Too many lookup attempts. */
	public const RATE_LIMITED = 'rate_limited';
	/** Access or start link expired, already used or unknown. */
	public const LINK_INVALID = 'link_invalid';
	/** Order or request that does not exist or is not the visitor's (one message for both). */
	public const NOT_FOUND = 'not_found';
	/** Nonce missing or expired. */
	public const EXPIRED = 'expired';
	/** Guest session ended. */
	public const SESSION_ENDED = 'session_ended';
	/** Request created. */
	public const SUBMITTED = 'submitted';
	/** Something failed on the server (nothing was stored). */
	public const FAILED = 'failed';
	/** Request cancelled by the customer. */
	public const CANCELLED = 'cancelled';
	/** The request is no longer `requested`, so it cannot be cancelled. */
	public const NOT_CANCELLABLE = 'not_cancellable';

	public const MAX_ERRORS = 50;

	/**
	 * Every notice code.
	 *
	 * @return string[]
	 */
	public static function codes(): array {
		return array(
			self::LINK_SENT,
			self::RATE_LIMITED,
			self::LINK_INVALID,
			self::NOT_FOUND,
			self::EXPIRED,
			self::SESSION_ENDED,
			self::SUBMITTED,
			self::FAILED,
			self::CANCELLED,
			self::NOT_CANCELLABLE,
		);
	}

	/**
	 * A notice code from the query string, or '' when it is not on the allow-list.
	 *
	 * @param mixed $raw Raw query value.
	 */
	public static function parse_notice( $raw ): string {
		return is_string( $raw ) && in_array( $raw, self::codes(), true ) ? $raw : '';
	}

	/**
	 * Error list for a redirect URL.
	 *
	 * @param array<int, array{code: string, item_id: int}> $errors      Errors from RequestValidator (or an extension).
	 * @param string[]                                      $extra_codes Codes registered by extensions (Labels::extension_messages(), since 1.1.0).
	 */
	public static function encode_errors( array $errors, array $extra_codes = array() ): string {
		$parts = array();
		$codes = array_merge( RequestValidator::codes(), $extra_codes );

		foreach ( $errors as $error ) {
			if ( ! in_array( $error['code'], $codes, true ) ) {
				continue;
			}
			$part           = $error['code'] . ( $error['item_id'] > 0 ? '.' . $error['item_id'] : '' );
			$parts[ $part ] = $part;
		}

		return implode( ',', array_slice( array_values( $parts ), 0, self::MAX_ERRORS ) );
	}

	/**
	 * Errors from the query string.
	 *
	 * Unknown codes are dropped. An item ID that is not one of `$item_ids`
	 * (the lines shown on the form) is replaced by 0.
	 *
	 * @param mixed    $raw         Raw query value.
	 * @param int[]    $item_ids    Order item IDs on the form.
	 * @param string[] $extra_codes Codes registered by extensions (Labels::extension_messages(), since 1.1.0).
	 * @return array<int, array{code: string, item_id: int}>
	 */
	public static function decode_errors( $raw, array $item_ids, array $extra_codes = array() ): array {
		if ( ! is_string( $raw ) || '' === $raw || strlen( $raw ) > 2000 ) {
			return array();
		}

		$codes  = array_merge( RequestValidator::codes(), $extra_codes );
		$errors = array();
		foreach ( array_slice( explode( ',', $raw ), 0, self::MAX_ERRORS ) as $part ) {
			if ( 1 !== preg_match( '/^([a-z0-9_]{1,40})(?:\.([1-9]\d{0,18}))?\z/', $part, $match ) ) {
				continue;
			}
			if ( ! in_array( $match[1], $codes, true ) ) {
				continue;
			}

			$item_id  = isset( $match[2] ) ? (int) $match[2] : 0;
			$errors[] = array(
				'code'    => $match[1],
				'item_id' => in_array( $item_id, $item_ids, true ) ? $item_id : 0,
			);
		}

		return $errors;
	}

	/**
	 * Messages registered by extensions (`dhyan_returns_error_messages`), kept
	 * when the code matches `^[a-z0-9_]{3,40}$`, is not one of the plugin's
	 * own codes (which can never be overridden) and the message is a
	 * non-empty string.
	 *
	 * @since 1.1.0
	 *
	 * @param mixed $raw Filtered value (code ⇒ message).
	 * @return array<string, string>
	 */
	public static function extension_messages( $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$messages = array();
		foreach ( $raw as $code => $message ) {
			if ( ! is_string( $code ) || 1 !== preg_match( '/^[a-z0-9_]{3,40}\z/', $code ) || in_array( $code, RequestValidator::codes(), true ) ) {
				continue;
			}
			if ( ! is_string( $message ) || '' === trim( $message ) ) {
				continue;
			}
			$messages[ $code ] = trim( $message );
		}

		return $messages;
	}

	/**
	 * Errors returned by `dhyan_returns_submission_errors`: entries with an
	 * allow-listed code and an order item ID of the order (or 0), at most
	 * MAX_ERRORS. Anything else is dropped; a value that is not an array
	 * counts as no error.
	 *
	 * @since 1.1.0
	 *
	 * @param mixed    $raw      Filtered value.
	 * @param string[] $codes    Allow-listed codes (the plugin's own and the registered ones).
	 * @param int[]    $item_ids Order item IDs of the order.
	 * @return array<int, array{code: string, item_id: int}>
	 */
	public static function extension_errors( $raw, array $codes, array $item_ids ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$errors = array();
		foreach ( $raw as $error ) {
			if ( ! is_array( $error ) || ! is_string( $error['code'] ?? null ) || ! in_array( $error['code'], $codes, true ) ) {
				continue;
			}
			$item_id = $error['item_id'] ?? 0;
			if ( ! is_int( $item_id ) || ( 0 !== $item_id && ! in_array( $item_id, $item_ids, true ) ) ) {
				continue;
			}
			$errors[] = array(
				'code'    => $error['code'],
				'item_id' => $item_id,
			);
			if ( count( $errors ) >= self::MAX_ERRORS ) {
				break;
			}
		}

		return $errors;
	}
}
