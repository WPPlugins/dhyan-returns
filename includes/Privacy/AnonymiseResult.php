<?php
/**
 * Outcome of anonymising one return request.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Privacy;

defined( 'ABSPATH' ) || exit;

/**
 * What Anonymiser::anonymise() did. Carries the request number and order
 * ID only, never personal data.
 */
final class AnonymiseResult {

	/** The request was anonymised now. */
	public const ANONYMISED = 'anonymised';

	/** The request carried the marker already; nothing written. */
	public const ALREADY = 'already';

	/** The request is open (requested, approved, received); nothing written. */
	public const OPEN = 'open';

	/** No request with that ID. */
	public const MISSING = 'missing';

	/** The order lock was not granted; nothing written. */
	public const BUSY = 'busy';

	/** The database write failed and was rolled back. */
	public const FAILED = 'failed';

	/**
	 * One of the constants above.
	 *
	 * @var string
	 */
	private string $outcome;

	/**
	 * Request number (R-000123), '' when missing.
	 *
	 * @var string
	 */
	private string $number;

	/**
	 * WooCommerce order ID, 0 when missing.
	 *
	 * @var int
	 */
	private int $order_id;

	/**
	 * Whether a refund is recorded for the request.
	 *
	 * @var bool
	 */
	private bool $refund;

	/**
	 * Whether store credit is recorded for the request.
	 *
	 * @var bool
	 */
	private bool $credit;

	/**
	 * Constructor.
	 *
	 * @param string $outcome  One of the constants.
	 * @param string $number   Request number.
	 * @param int    $order_id Order ID.
	 * @param bool   $refund   Refund recorded.
	 * @param bool   $credit   Store credit recorded.
	 */
	public function __construct( string $outcome, string $number = '', int $order_id = 0, bool $refund = false, bool $credit = false ) {
		$this->outcome  = $outcome;
		$this->number   = $number;
		$this->order_id = $order_id;
		$this->refund   = $refund;
		$this->credit   = $credit;
	}

	/**
	 * One of the constants.
	 */
	public function get_outcome(): string {
		return $this->outcome;
	}

	/**
	 * Whether rows were changed.
	 */
	public function is_anonymised(): bool {
		return self::ANONYMISED === $this->outcome;
	}

	/**
	 * Request number.
	 */
	public function get_number(): string {
		return $this->number;
	}

	/**
	 * Order ID.
	 */
	public function get_order_id(): int {
		return $this->order_id;
	}

	/**
	 * Whether a refund is recorded.
	 */
	public function has_refund(): bool {
		return $this->refund;
	}

	/**
	 * Whether store credit is recorded.
	 */
	public function has_credit(): bool {
		return $this->credit;
	}
}
