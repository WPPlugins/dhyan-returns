<?php
/**
 * Result of StoreCreditService::issue().
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Resolution;

defined( 'ABSPATH' ) || exit;

/**
 * The store credit of a request (issued now or found from an earlier
 * attempt), or a fixed error code when the coupon could not be saved. The
 * coupon code is deliberately not part of the outcome: it is read from the
 * coupon by ID only where it is shown to the customer (M7 email).
 *
 * The credit is a WooCommerce coupon (destination `coupon`, reference = the
 * coupon ID), or, since 1.1.0, a credit an extension recorded elsewhere
 * through `dhyan_returns_pre_issue_store_credit` (another destination, a
 * reference ID of the extension's own, coupon ID 0).
 *
 * @api Stable within extension API 1.
 */
final class CreditOutcome {

	/** The coupon could not be saved; nothing was recorded. */
	public const ERROR_CREDIT_FAILED = 'credit_failed';

	/** Destination of a WooCommerce coupon. */
	public const DESTINATION_COUPON = 'coupon';

	/**
	 * WooCommerce coupon ID (0 on error).
	 *
	 * @var int
	 */
	private int $coupon_id;

	/**
	 * Credit amount.
	 *
	 * @var string
	 */
	private string $amount;

	/**
	 * Expiry (UTC, Y-m-d H:i:s) or empty for no expiry.
	 *
	 * @var string
	 */
	private string $expires_at;

	/**
	 * Whether the coupon existed already (a retry).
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
	 * Where the credit went: `coupon`, or an extension's destination key.
	 *
	 * @var string
	 */
	private string $destination;

	/**
	 * The coupon ID, or the extension's reference ID (0 on error).
	 *
	 * @var int
	 */
	private int $reference_id;

	/**
	 * Use the named constructors.
	 *
	 * @param int    $coupon_id    Coupon ID.
	 * @param string $amount       Amount.
	 * @param string $expires_at   Expiry or empty.
	 * @param bool   $existing     From an earlier attempt.
	 * @param string $error        Error code.
	 * @param string $destination  Destination key.
	 * @param int    $reference_id Reference ID (the coupon ID for a coupon).
	 */
	private function __construct( int $coupon_id, string $amount, string $expires_at, bool $existing, string $error, string $destination = self::DESTINATION_COUPON, int $reference_id = -1 ) {
		$this->coupon_id    = $coupon_id;
		$this->amount       = $amount;
		$this->expires_at   = $expires_at;
		$this->existing     = $existing;
		$this->error        = $error;
		$this->destination  = $destination;
		$this->reference_id = $reference_id < 0 ? $coupon_id : $reference_id;
	}

	/**
	 * A coupon issued now.
	 *
	 * @param int    $coupon_id  Coupon ID.
	 * @param string $amount     Amount.
	 * @param string $expires_at Expiry or empty.
	 */
	public static function issued( int $coupon_id, string $amount, string $expires_at ): self {
		return new self( $coupon_id, $amount, $expires_at, false, '' );
	}

	/**
	 * The credit of an earlier attempt (nothing new was issued).
	 *
	 * @param int    $coupon_id    Coupon ID (0 for a credit recorded by an extension).
	 * @param string $amount       Amount.
	 * @param string $expires_at   Expiry or empty.
	 * @param string $destination  Destination key (`coupon` by default).
	 * @param int    $reference_id Reference ID (-1 = the coupon ID).
	 */
	public static function existing( int $coupon_id, string $amount, string $expires_at, string $destination = self::DESTINATION_COUPON, int $reference_id = -1 ): self {
		return new self( $coupon_id, $amount, $expires_at, true, '', $destination, $reference_id );
	}

	/**
	 * A credit an extension recorded outside WooCommerce coupons (no coupon, no expiry).
	 *
	 * @param string $destination  Destination key (not `coupon`).
	 * @param int    $reference_id The extension's reference ID (1 or more).
	 * @param string $amount       Amount.
	 */
	public static function recorded( string $destination, int $reference_id, string $amount ): self {
		return new self( 0, $amount, '', false, '', $destination, $reference_id );
	}

	/**
	 * The value of `dhyan_returns_pre_issue_store_credit` as a recorded
	 * credit, or null when it is not a valid one (null, another type, a
	 * destination that is not a lower-case key of 1 to 40 characters or is
	 * `coupon`, a reference below 1, or an amount other than the one that was
	 * validated). Pure: no WordPress calls.
	 *
	 * @param mixed  $issued Filtered value.
	 * @param string $amount The validated amount the filter was given.
	 */
	public static function from_filter( $issued, string $amount ): ?self {
		if ( ! is_array( $issued ) ) {
			return null;
		}

		$destination = $issued['destination'] ?? null;
		$reference   = $issued['reference_id'] ?? null;
		$value       = $issued['amount'] ?? null;

		if ( ! is_string( $destination ) || 1 !== preg_match( '/^[a-z0-9_-]{1,40}\z/', $destination ) || self::DESTINATION_COUPON === $destination ) {
			return null;
		}
		if ( ! is_int( $reference ) || $reference < 1 ) {
			return null;
		}
		if ( ! is_string( $value ) || $value !== $amount ) {
			return null;
		}

		return self::recorded( $destination, $reference, $amount );
	}

	/**
	 * The coupon could not be saved.
	 *
	 * @param string $error One of the ERROR_* constants.
	 */
	public static function failed( string $error = self::ERROR_CREDIT_FAILED ): self {
		return new self( 0, '0', '', false, $error );
	}

	/**
	 * Whether a credit settles the request: a coupon, or a credit an
	 * extension recorded with a reference.
	 */
	public function is_success(): bool {
		if ( '' !== $this->error ) {
			return false;
		}

		return self::DESTINATION_COUPON === $this->destination ? $this->coupon_id > 0 : $this->reference_id > 0;
	}

	/**
	 * Destination: `coupon`, or the extension's destination key.
	 *
	 * @since 1.1.0
	 */
	public function get_destination(): string {
		return $this->destination;
	}

	/**
	 * The coupon ID for a coupon, or the extension's reference ID.
	 *
	 * @since 1.1.0
	 */
	public function get_reference_id(): int {
		return $this->reference_id;
	}

	/**
	 * WooCommerce coupon ID.
	 */
	public function get_coupon_id(): int {
		return $this->coupon_id;
	}

	/**
	 * Amount.
	 */
	public function get_amount(): string {
		return $this->amount;
	}

	/**
	 * Expiry (UTC) or empty.
	 */
	public function get_expires_at(): string {
		return $this->expires_at;
	}

	/**
	 * Whether the coupon came from an earlier attempt.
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
