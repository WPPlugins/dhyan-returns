<?php
/**
 * A return request that failed validation.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Requests;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown by `RequestService::create()` when the submitted request breaks a
 * rule. Carries error codes only (never user input), each optionally tied to
 * an order item ID that was confirmed to belong to the order.
 *
 * @api Stable within extension API 1 (returned by Api\Api since 1.1.0).
 */
final class ValidationException extends \RuntimeException {

	/**
	 * Errors.
	 *
	 * @var array<int, array{code: string, item_id: int}>
	 */
	private array $errors;

	/**
	 * Constructor.
	 *
	 * @param array<int, array{code: string, item_id: int}> $errors Errors (at least one).
	 */
	public function __construct( array $errors ) {
		parent::__construct( 'The return request is not valid.' );

		$this->errors = array_values( $errors );
	}

	/**
	 * Errors: code (one of RequestValidator::ERROR_*) and the order item ID
	 * (0 for an error about the whole request).
	 *
	 * @return array<int, array{code: string, item_id: int}>
	 */
	public function get_errors(): array {
		return $this->errors;
	}

	/**
	 * The error codes alone, without duplicates.
	 *
	 * @return string[]
	 */
	public function get_codes(): array {
		return array_values( array_unique( array_column( $this->errors, 'code' ) ) );
	}
}
