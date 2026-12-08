<?php
/**
 * Result of RefundService::refund().
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Resolution;

defined( 'ABSPATH' ) || exit;

/**
 * Either the WooCommerce refund that settles the request (created now, or
 * found from an earlier attempt), or a fixed error code when WooCommerce
 * refused the refund. Validation problems are thrown as
 * `Requests\ValidationException` instead and never reach an outcome.
 */
final class RefundOutcome {

	/** WooCommerce (or the payment gateway) refused the refund; nothing was recorded. */
	public const ERROR_REFUND_FAILED = 'refund_failed';

	/**
	 * WooCommerce refund ID (0 on error).
	 *
	 * @var int
	 */
	private int $refund_id;

	/**
	 * Refund amount (decimal string; '0' on error).
	 *
	 * @var string
	 */
	private string $amount;

	/**
	 * Whether the payment gateway was asked to refund.
	 *
	 * @var bool
	 */
	private bool $gateway;

	/**
	 * Whether the refund already existed (a retry).
	 *
	 * @var bool
	 */
	private bool $existing;

	/**
	 * Error code, empty on success.
	 *
	 * @var string
	 */
	private string $error;

	/**
	 * Use the named constructors.
	 *
	 * @param int    $refund_id Refund ID.
	 * @param string $amount    Amount.
	 * @param bool   $gateway   Gateway refund.
	 * @param bool   $existing  Found from an earlier attempt.
	 * @param string $error     Error code.
	 */
	private function __construct( int $refund_id, string $amount, bool $gateway, bool $existing, string $error ) {
		$this->refund_id = $refund_id;
		$this->amount    = $amount;
		$this->gateway   = $gateway;
		$this->existing  = $existing;
		$this->error     = $error;
	}

	/**
	 * A refund created now.
	 *
	 * @param int    $refund_id Refund ID.
	 * @param string $amount    Amount.
	 * @param bool   $gateway   Whether the gateway refunded the payment.
	 */
	public static function created( int $refund_id, string $amount, bool $gateway ): self {
		return new self( $refund_id, $amount, $gateway, false, '' );
	}

	/**
	 * The refund of an earlier attempt (nothing new was refunded).
	 *
	 * @param int    $refund_id Refund ID.
	 * @param string $amount    Amount.
	 * @param bool   $gateway   Whether the gateway refunded the payment.
	 */
	public static function existing( int $refund_id, string $amount, bool $gateway ): self {
		return new self( $refund_id, $amount, $gateway, true, '' );
	}

	/**
	 * WooCommerce refused; nothing was recorded and a retry may work.
	 *
	 * @param string $error One of the ERROR_* constants.
	 */
	public static function failed( string $error = self::ERROR_REFUND_FAILED ): self {
		return new self( 0, '0', false, false, $error );
	}

	/**
	 * Whether a refund settles the request.
	 */
	public function is_success(): bool {
		return '' === $this->error && $this->refund_id > 0;
	}

	/**
	 * WooCommerce refund ID (0 on error).
	 */
	public function get_refund_id(): int {
		return $this->refund_id;
	}

	/**
	 * Amount.
	 */
	public function get_amount(): string {
		return $this->amount;
	}

	/**
	 * Whether the payment gateway was asked to refund (false = manual refund).
	 */
	public function is_gateway_refund(): bool {
		return $this->gateway;
	}

	/**
	 * Whether the refund came from an earlier attempt.
	 */
	public function is_existing(): bool {
		return $this->existing;
	}

	/**
	 * Error code (empty on success).
	 */
	public function get_error(): string {
		return $this->error;
	}
}
