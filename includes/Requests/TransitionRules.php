<?php
/**
 * Rules of request transitions and resolutions (pure).
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Requests;

use DhyanSoftware\Returns\Domain\Resolution;
use DhyanSoftware\Returns\Domain\Status;

defined( 'ABSPATH' ) || exit;

/**
 * Decides whether a transition or a resolution action may run, from plain
 * values the request service read under the order lock. The state machine
 * itself is `Domain\Status`; this class adds what depends on the request
 * (resolution, recorded refund or credit, required text).
 *
 * Plain PHP (no WordPress calls), so it is unit-tested without WordPress.
 */
final class TransitionRules {

	/** Longest message, reason or note (characters). */
	public const MAX_TEXT_LENGTH = 2000;

	/** Statuses in which money may move (security strategy 10 §1). */
	public const SETTLEABLE = array( Status::APPROVED, Status::RECEIVED );

	/**
	 * Errors for a status change (empty = allowed).
	 *
	 * @param string $from          Current status (read under the lock).
	 * @param string $to            Target status.
	 * @param string $actor         Actor constant.
	 * @param string $resolution    Request resolution.
	 * @param bool   $settled       Whether a refund or a store credit is recorded for the request.
	 * @param string $text          Sanitized message, reason or note.
	 * @param bool   $text_required Whether the text must not be empty (reject).
	 * @return string[] Error codes.
	 */
	public static function check( string $from, string $to, string $actor, string $resolution, bool $settled, string $text, bool $text_required ): array {
		if ( ! Status::can_transition( $from, $to, $actor ) ) {
			return array( ActionError::INVALID_TRANSITION );
		}

		$errors = self::check_text( $text, $text_required );

		if ( Status::COMPLETED === $to && ! self::may_complete( $resolution, $settled ) ) {
			$errors[] = ActionError::RESOLUTION_PENDING;
		}

		return $errors;
	}

	/**
	 * Whether a request may be completed: an exchange (fulfilled by the
	 * merchant by hand), or once its refund or store credit is recorded.
	 *
	 * @param string $resolution Request resolution.
	 * @param bool   $settled    Whether a refund or a store credit is recorded.
	 */
	public static function may_complete( string $resolution, bool $settled ): bool {
		return $settled || Resolution::EXCHANGE === $resolution;
	}

	/**
	 * Errors for a text field.
	 *
	 * @param string $text     Sanitized text.
	 * @param bool   $required Whether it must not be empty.
	 * @return string[]
	 */
	public static function check_text( string $text, bool $required ): array {
		if ( $required && '' === trim( $text ) ) {
			return array( ActionError::REASON_REQUIRED );
		}
		if ( mb_strlen( $text, 'UTF-8' ) > self::MAX_TEXT_LENGTH ) {
			return array( ActionError::TEXT_TOO_LONG );
		}

		return array();
	}

	/**
	 * Errors for a refund or a store credit (money may move).
	 *
	 * @param string $status     Current status.
	 * @param string $resolution Request resolution.
	 * @param string $expected   Resolution::REFUND or Resolution::STORE_CREDIT.
	 * @param bool   $settled    Whether a refund or a store credit is recorded already.
	 * @return string[]
	 */
	public static function check_settlement( string $status, string $resolution, string $expected, bool $settled ): array {
		if ( ! in_array( $status, self::SETTLEABLE, true ) ) {
			return array( ActionError::STATUS_INVALID );
		}
		if ( $settled ) {
			return array( ActionError::ALREADY_RESOLVED );
		}
		if ( $expected !== $resolution ) {
			return array( ActionError::RESOLUTION_MISMATCH );
		}

		return array();
	}

	/**
	 * Errors for a change of resolution by the merchant.
	 *
	 * @param string $status  Current status.
	 * @param string $from    Current resolution.
	 * @param string $to      New resolution.
	 * @param bool   $settled Whether a refund or a store credit is recorded already.
	 * @return string[]
	 */
	public static function check_resolution_change( string $status, string $from, string $to, bool $settled ): array {
		if ( ! Resolution::is_valid( $to ) ) {
			return array( ActionError::RESOLUTION_INVALID );
		}
		if ( Status::is_final( $status ) || ! Status::is_valid( $status ) ) {
			return array( ActionError::INVALID_TRANSITION );
		}
		if ( $settled ) {
			return array( ActionError::ALREADY_RESOLVED );
		}
		if ( $from === $to ) {
			return array( ActionError::RESOLUTION_INVALID );
		}

		return array();
	}
}
