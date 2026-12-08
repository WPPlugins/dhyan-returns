<?php
/**
 * Plain copy of an order, as far as eligibility is concerned.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Eligibility;

use DateTimeImmutable;

defined( 'ABSPATH' ) || exit;

/**
 * Everything the rules need to know about an order. Datetimes are UTC.
 */
final class OrderSnapshot {

	/**
	 * Order status, with or without the `wc-` prefix.
	 *
	 * @var string
	 */
	private string $status;

	/**
	 * When the order was completed, null if it never was.
	 *
	 * @var DateTimeImmutable|null
	 */
	private ?DateTimeImmutable $completed_at;

	/**
	 * When the order was created.
	 *
	 * @var DateTimeImmutable|null
	 */
	private ?DateTimeImmutable $created_at;

	/**
	 * The moment the rules judge against.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $now;

	/**
	 * Order lines.
	 *
	 * @var ItemSnapshot[]
	 */
	private array $items;

	/**
	 * Constructor.
	 *
	 * @param string                 $status       Order status (`completed` or `wc-completed`).
	 * @param DateTimeImmutable|null $completed_at Completion time (UTC).
	 * @param DateTimeImmutable|null $created_at   Creation time (UTC).
	 * @param DateTimeImmutable      $now          Current time (UTC).
	 * @param ItemSnapshot[]         $items        Order lines.
	 */
	public function __construct(
		string $status,
		?DateTimeImmutable $completed_at,
		?DateTimeImmutable $created_at,
		DateTimeImmutable $now,
		array $items
	) {
		$this->status       = $status;
		$this->completed_at = $completed_at;
		$this->created_at   = $created_at;
		$this->now          = $now;
		$this->items        = array_values( $items );
	}

	/**
	 * Order status.
	 */
	public function get_status(): string {
		return $this->status;
	}

	/**
	 * Completion time.
	 */
	public function get_completed_at(): ?DateTimeImmutable {
		return $this->completed_at;
	}

	/**
	 * Creation time.
	 */
	public function get_created_at(): ?DateTimeImmutable {
		return $this->created_at;
	}

	/**
	 * Current time.
	 */
	public function get_now(): DateTimeImmutable {
		return $this->now;
	}

	/**
	 * Order lines.
	 *
	 * @return ItemSnapshot[]
	 */
	public function get_items(): array {
		return $this->items;
	}
}
