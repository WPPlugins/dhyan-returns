<?php
/**
 * Raised when a status change is not allowed.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Domain;

use DomainException;

defined( 'ABSPATH' ) || exit;

/**
 * Invalid status transition.
 *
 * The message is fixed text (never shown to customers); the details are kept
 * as properties so callers can log them without putting unescaped values into
 * output.
 */
final class InvalidTransition extends DomainException {

	/**
	 * Status the request was in.
	 *
	 * @var string
	 */
	private string $from = '';

	/**
	 * Status that was requested.
	 *
	 * @var string
	 */
	private string $to = '';

	/**
	 * Actor type that asked for the change.
	 *
	 * @var string
	 */
	private string $actor = '';

	/**
	 * Build the exception.
	 *
	 * @param string $from  Current status.
	 * @param string $to    Requested status.
	 * @param string $actor Actor type.
	 */
	public static function create( string $from, string $to, string $actor ): self {
		$exception        = new self( 'Status transition not allowed.' );
		$exception->from  = $from;
		$exception->to    = $to;
		$exception->actor = $actor;

		return $exception;
	}

	/**
	 * Status the request was in.
	 */
	public function get_from(): string {
		return $this->from;
	}

	/**
	 * Status that was requested.
	 */
	public function get_to(): string {
		return $this->to;
	}

	/**
	 * Actor type that asked for the change.
	 */
	public function get_actor(): string {
		return $this->actor;
	}
}
