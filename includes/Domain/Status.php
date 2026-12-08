<?php
/**
 * Return request status and its allowed transitions.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * The fixed set of request statuses (PHP 8.0 has no native enums).
 *
 * Lifecycle (docs/planning/09-technical-architecture-proposal.md §4.3):
 *
 *   requested -> approved | rejected | cancelled
 *   approved  -> received | completed
 *   received  -> completed
 *   rejected, cancelled, completed are final.
 *
 * `approved -> completed` covers requests that need no physical return
 * (type refund_only, or a "keep the item" rule). Whether a given request may use
 * it is decided by the request service from the request type, not here.
 */
final class Status {

	public const REQUESTED = 'requested';
	public const APPROVED  = 'approved';
	public const REJECTED  = 'rejected';
	public const RECEIVED  = 'received';
	public const COMPLETED = 'completed';
	public const CANCELLED = 'cancelled';

	/**
	 * Graph of transitions any authorised actor may follow.
	 *
	 * @var array<string, string[]>
	 */
	private const TRANSITIONS = array(
		self::REQUESTED => array( self::APPROVED, self::REJECTED, self::CANCELLED ),
		self::APPROVED  => array( self::RECEIVED, self::COMPLETED ),
		self::RECEIVED  => array( self::COMPLETED ),
		self::REJECTED  => array(),
		self::CANCELLED => array(),
		self::COMPLETED => array(),
	);

	/**
	 * Transitions a customer may make on their own request.
	 *
	 * @var array<string, string[]>
	 */
	private const CUSTOMER_TRANSITIONS = array(
		self::REQUESTED => array( self::CANCELLED ),
	);

	/**
	 * All statuses, in lifecycle order.
	 *
	 * @return string[]
	 */
	public static function all(): array {
		return array_keys( self::TRANSITIONS );
	}

	/**
	 * Whether a string is a known status.
	 *
	 * @param string $status Status to check.
	 */
	public static function is_valid( string $status ): bool {
		return array_key_exists( $status, self::TRANSITIONS );
	}

	/**
	 * Whether no further transition is possible.
	 *
	 * @param string $status Status to check.
	 */
	public static function is_final( string $status ): bool {
		return self::is_valid( $status ) && array() === self::TRANSITIONS[ $status ];
	}

	/**
	 * Statuses reachable from $from for the given actor.
	 *
	 * @param string $from  Current status.
	 * @param string $actor One of the Actor constants.
	 * @return string[]
	 */
	public static function next( string $from, string $actor ): array {
		if ( ! self::is_valid( $from ) || ! Actor::is_valid( $actor ) ) {
			return array();
		}

		if ( Actor::CUSTOMER === $actor ) {
			return self::CUSTOMER_TRANSITIONS[ $from ] ?? array();
		}

		return self::TRANSITIONS[ $from ];
	}

	/**
	 * Whether $actor may move a request from $from to $to.
	 *
	 * @param string $from  Current status.
	 * @param string $to    Target status.
	 * @param string $actor One of the Actor constants.
	 */
	public static function can_transition( string $from, string $to, string $actor ): bool {
		return in_array( $to, self::next( $from, $actor ), true );
	}

	/**
	 * Throw unless the transition is allowed.
	 *
	 * @param string $from  Current status.
	 * @param string $to    Target status.
	 * @param string $actor One of the Actor constants.
	 * @throws InvalidTransition When the transition is not allowed.
	 */
	public static function assert_transition( string $from, string $to, string $actor ): void {
		if ( ! self::can_transition( $from, $to, $actor ) ) {
			// The exception carries the values as properties; its message is fixed text.
			$exception = InvalidTransition::create( $from, $to, $actor );
			throw $exception;
		}
	}
}
