<?php
/**
 * Turns the posted item rows of the request form into request lines.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Portal;

use DhyanSoftware\Returns\Requests\RequestValidator;

defined( 'ABSPATH' ) || exit;

/**
 * Structural parsing only; what may be returned is decided by
 * `RequestService` / `RequestValidator` on the server.
 *
 * Input shape: `lines[<order item ID>][qty|reason|comment]`. Rules:
 * - at most `$max_lines` rows are read (the order's line count); the rest is ignored;
 * - a row whose key is not a positive integer, or whose value is not an array, is ignored;
 * - other keys inside a row are ignored;
 * - quantity "0" or empty means "not selected" and drops the row; any other
 *   value that is not a whole number from 1 to 999999 becomes 0, which the
 *   validator rejects as `qty_invalid` (so junk is reported, not guessed);
 * - reason through `sanitize_key()` (max 40 characters), comment through
 *   `sanitize_textarea_field()` (max 1000 characters).
 *
 * The sanitizers are injected so the class is unit-tested without WordPress.
 */
final class LineParser {

	public const MAX_QTY = 999999;

	/**
	 * Comment sanitizer.
	 *
	 * @var callable(string): string
	 */
	private $sanitize_comment;

	/**
	 * Reason sanitizer.
	 *
	 * @var callable(string): string
	 */
	private $sanitize_reason;

	/**
	 * Constructor.
	 *
	 * @param callable|null $sanitize_comment Comment sanitizer (default sanitize_textarea_field()).
	 * @param callable|null $sanitize_reason  Reason sanitizer (default sanitize_key()).
	 */
	public function __construct( ?callable $sanitize_comment = null, ?callable $sanitize_reason = null ) {
		$this->sanitize_comment = $sanitize_comment ?? 'sanitize_textarea_field';
		$this->sanitize_reason  = $sanitize_reason ?? 'sanitize_key';
	}

	/**
	 * Parse the posted rows.
	 *
	 * @param mixed $raw       The posted `lines` value (already unslashed).
	 * @param int   $max_lines Most rows to read.
	 * @return array<int, array{order_item_id: int, qty: int, reason_code: string, comment: string}>
	 */
	public function parse( $raw, int $max_lines ): array {
		if ( ! is_array( $raw ) || $max_lines < 1 ) {
			return array();
		}

		$lines = array();
		$read  = 0;

		foreach ( $raw as $key => $row ) {
			if ( $read >= $max_lines ) {
				break;
			}
			++$read;

			$item_id = self::to_item_id( $key );
			if ( $item_id < 1 || ! is_array( $row ) ) {
				continue;
			}

			$qty = self::to_qty( $row['qty'] ?? null );
			if ( null === $qty ) {
				continue;
			}

			$lines[] = array(
				'order_item_id' => $item_id,
				'qty'           => $qty,
				'reason_code'   => $this->reason( $row['reason'] ?? null ),
				'comment'       => $this->comment( $row['comment'] ?? null ),
			);
		}

		return $lines;
	}

	/**
	 * Order item ID from a row key.
	 *
	 * @param int|string $key Row key.
	 */
	private static function to_item_id( $key ): int {
		if ( is_int( $key ) ) {
			return $key;
		}

		return 1 === preg_match( '/^[1-9]\d{0,18}\z/', $key ) ? (int) $key : 0;
	}

	/**
	 * Quantity: null = not selected, 0 = invalid, otherwise 1..MAX_QTY.
	 *
	 * @param mixed $raw Posted value.
	 */
	private static function to_qty( $raw ): ?int {
		if ( null === $raw ) {
			return null;
		}
		if ( ! is_string( $raw ) && ! is_int( $raw ) ) {
			return 0;
		}

		$value = trim( (string) $raw );
		if ( '' === $value || 1 === preg_match( '/^0+\z/', $value ) ) {
			return null;
		}

		if ( 1 !== preg_match( '/^\d{1,6}\z/', $value ) ) {
			return 0;
		}

		$qty = (int) $value;

		return $qty <= self::MAX_QTY ? $qty : 0;
	}

	/**
	 * Reason code.
	 *
	 * @param mixed $raw Posted value.
	 */
	private function reason( $raw ): string {
		if ( ! is_string( $raw ) ) {
			return '';
		}

		return substr( (string) ( $this->sanitize_reason )( $raw ), 0, 40 );
	}

	/**
	 * Comment.
	 *
	 * @param mixed $raw Posted value.
	 */
	private function comment( $raw ): string {
		if ( ! is_string( $raw ) ) {
			return '';
		}

		// Bound the work on oversized input before sanitizing, then cap the clean text.
		$raw = mb_substr( $raw, 0, RequestValidator::MAX_COMMENT_LENGTH * 4, 'UTF-8' );

		return mb_substr( (string) ( $this->sanitize_comment )( $raw ), 0, RequestValidator::MAX_COMMENT_LENGTH, 'UTF-8' );
	}
}
