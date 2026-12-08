<?php
/**
 * What the importer will do with one source record.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Import;

use DateTimeImmutable;

defined( 'ABSPATH' ) || exit;

/**
 * The Mapper's answer for one record (M17): either a skip with a reason
 * code, or the request to store, its lines and the facts for its private
 * note. Plain PHP, unit-tested.
 */
final class ImportPlan {

	/**
	 * Skip reason ('' = import).
	 *
	 * @var string
	 */
	public string $skip = '';

	/**
	 * Import key, unique per source entry (`wps_rma:<order ID>:<entry key>`).
	 *
	 * @var string
	 */
	public string $key = '';

	/**
	 * Source ID.
	 *
	 * @var string
	 */
	public string $source = '';

	/**
	 * Order ID.
	 *
	 * @var int
	 */
	public int $order_id = 0;

	/**
	 * Request type (RequestType constant).
	 *
	 * @var string
	 */
	public string $type = '';

	/**
	 * Status (Status constant).
	 *
	 * @var string
	 */
	public string $status = '';

	/**
	 * Outcome (Resolution constant).
	 *
	 * @var string
	 */
	public string $resolution = '';

	/**
	 * Customer ID (0 = guest).
	 *
	 * @var int
	 */
	public int $customer_id = 0;

	/**
	 * Billing email of the order.
	 *
	 * @var string
	 */
	public string $customer_email = '';

	/**
	 * Order currency or ''.
	 *
	 * @var string
	 */
	public string $currency = '';

	/**
	 * When the customer made the request (UTC).
	 *
	 * @var DateTimeImmutable|null
	 */
	public ?DateTimeImmutable $created_at = null;

	/**
	 * Last change in the source (UTC).
	 *
	 * @var DateTimeImmutable|null
	 */
	public ?DateTimeImmutable $updated_at = null;

	/**
	 * When it was closed (UTC), for completed and cancelled requests.
	 *
	 * @var DateTimeImmutable|null
	 */
	public ?DateTimeImmutable $closed_at = null;

	/**
	 * Lines to store.
	 *
	 * @var array<int, array{order_item_id: int, product_id: int, variation_id: int, qty: int, reason_code: string, comment: string}>
	 */
	public array $items = array();

	/**
	 * Per order item of the lines: the quantity ordered minus the quantity
	 * WooCommerce refunded (the same base as the eligibility rules).
	 *
	 * @var array<int, int>
	 */
	public array $available = array();

	/**
	 * Facts for the private note: amount, shipping, refund method, whether
	 * the refund was processed, keep item, the order's refunds, the
	 * attachments, the lines not taken over, the quantities reduced to the
	 * ordered quantity (clamped) and to what other requests left (claimed).
	 *
	 * @var array{amount: string, shipping: string, refund_method: string, refund_done: bool, keep_item: bool, refunds: array<int, array{id: int, amount: string, time: int}>, attachments: string[], dropped: array<int, array{item_id: string, reason: string}>, clamped: array<int, int>, claimed: array<int, int>}
	 */
	public array $facts = array(
		'amount'        => '',
		'shipping'      => '',
		'refund_method' => '',
		'refund_done'   => false,
		'keep_item'     => false,
		'refunds'       => array(),
		'attachments'   => array(),
		'dropped'       => array(),
		'clamped'       => array(),
		'claimed'       => array(),
	);

	/**
	 * A plan that skips a record.
	 *
	 * @param string $reason   Skip reason (a Mapper::SKIP_* value).
	 * @param int    $order_id Order ID.
	 * @param string $source   Source ID.
	 */
	public static function skipped( string $reason, int $order_id, string $source ): self {
		$plan           = new self();
		$plan->skip     = $reason;
		$plan->order_id = $order_id;
		$plan->source   = $source;

		return $plan;
	}

	/**
	 * Whether the record is imported.
	 */
	public function imports(): bool {
		return '' === $this->skip;
	}
}
