<?php
/**
 * At-a-glance counts (pure).
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Admin;

use DhyanSoftware\Returns\Domain\Status;

defined( 'ABSPATH' ) || exit;

/**
 * The parts of the at-a-glance counts that need no WordPress: which statuses
 * need the merchant, the menu count bubble, the "N (M open)" text of the
 * orders-list column, the per-order tally of a grouped query and the top
 * reasons with their labels.
 *
 * Plain PHP (no WordPress calls), so it is unit-tested without WordPress.
 * Texts arrive translated from the caller; this class escapes what it
 * builds into markup itself.
 */
final class Counts {

	/**
	 * Statuses where the merchant must act: a new request to decide on, an
	 * approved one waiting for the parcel or the money, a received one
	 * waiting for the refund, credit or exchange. Every other status is final.
	 */
	public const NEEDS_ACTION = array( Status::REQUESTED, Status::APPROVED, Status::RECEIVED );

	/** Largest number the bubble prints; above it shows "99+". */
	public const BUBBLE_MAX = 99;


	/**
	 * Requests that need the merchant, from counts per status.
	 *
	 * @param array<string, mixed> $counts Status => count.
	 */
	public static function needs_action( array $counts ): int {
		$total = 0;
		foreach ( self::NEEDS_ACTION as $status ) {
			$value  = $counts[ $status ] ?? 0;
			$total += is_int( $value ) && $value > 0 ? $value : 0;
		}

		return $total;
	}

	/**
	 * Whether a status needs the merchant (an "open" request).
	 *
	 * @param string $status Status.
	 */
	public static function is_open( string $status ): bool {
		return in_array( $status, self::NEEDS_ACTION, true );
	}

	/**
	 * The number as the bubble prints it ("99+" above the cap).
	 *
	 * @param int $count Count.
	 */
	public static function display( int $count ): string {
		return $count > self::BUBBLE_MAX ? self::BUBBLE_MAX . '+' : (string) max( 0, $count );
	}

	/**
	 * WordPress's menu count bubble, or '' when there is nothing to do.
	 *
	 * @param int    $count              Requests that need action.
	 * @param string $screen_reader_text Translated text for screen readers ("3 return requests need action").
	 */
	public static function bubble( int $count, string $screen_reader_text ): string {
		if ( $count < 1 ) {
			return '';
		}

		$display = self::display( $count );

		return sprintf(
			' <span class="awaiting-mod count-%1$d"><span class="pending-count" aria-hidden="true">%2$s</span><span class="screen-reader-text">%3$s</span></span>',
			min( $count, self::BUBBLE_MAX + 1 ),
			self::escape( $display ),
			self::escape( $screen_reader_text )
		);
	}

	/**
	 * The orders-list text: "—" for none, "2" when none is open, else the
	 * format filled with the total and the open count ("2 (1 open)").
	 *
	 * @param int    $total       Requests of the order.
	 * @param int    $open        Open requests of the order.
	 * @param string $with_open   Translated format with %1$d (total) and %2$d (open).
	 * @param string $none        Text for an order without requests.
	 */
	public static function order_label( int $total, int $open, string $with_open, string $none = '—' ): string {
		if ( $total < 1 ) {
			return $none;
		}

		$open = min( max( 0, $open ), $total );
		if ( 0 === $open ) {
			return (string) $total;
		}

		return sprintf( $with_open, $total, $open );
	}

	/**
	 * Tally rows of `order_id, status, total` into totals and open counts per order.
	 *
	 * @param array<int, mixed> $rows      Rows from the grouped query.
	 * @param int[]             $order_ids Orders of the page (each gets an entry, 0/0 when absent).
	 * @return array<int, array{total: int, open: int}>
	 */
	public static function per_order( array $rows, array $order_ids ): array {
		$tally = array();
		foreach ( $order_ids as $order_id ) {
			if ( $order_id > 0 ) {
				$tally[ $order_id ] = array(
					'total' => 0,
					'open'  => 0,
				);
			}
		}

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$order_id = (int) ( $row['order_id'] ?? 0 );
			$status   = (string) ( $row['status'] ?? '' );
			$count    = max( 0, (int) ( $row['total'] ?? 0 ) );
			if ( ! isset( $tally[ $order_id ] ) || ! Status::is_valid( $status ) ) {
				continue;
			}
			$tally[ $order_id ]['total'] += $count;
			if ( self::is_open( $status ) ) {
				$tally[ $order_id ]['open'] += $count;
			}
		}

		return $tally;
	}

	/**
	 * The top reasons with their labels: a code still in the settings gets
	 * its label, any other code is shown as the code itself, an empty code
	 * gets `$no_reason`. Every reason with at least one line, highest count first
	 * (ties by code).
	 *
	 * @param array<int, mixed>     $rows      Rows of `code`, `total`.
	 * @param array<string, string> $labels    Reason code => label (from the settings).
	 * @param string                $no_reason Text for an empty code.
	 * @return array<int, array{code: string, label: string, total: int}>
	 */
	public static function top_reasons( array $rows, array $labels, string $no_reason ): array {
		$reasons = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$code  = (string) ( $row['code'] ?? '' );
			$total = (int) ( $row['total'] ?? 0 );
			if ( $total < 1 ) {
				continue;
			}
			if ( '' === $code ) {
				$label = $no_reason;
			} else {
				$label = isset( $labels[ $code ] ) && '' !== $labels[ $code ] ? $labels[ $code ] : $code;
			}
			$reasons[] = array(
				'code'  => $code,
				'label' => $label,
				'total' => $total,
			);
		}

		usort(
			$reasons,
			static function ( array $a, array $b ): int {
				if ( $a['total'] !== $b['total'] ) {
					return $b['total'] <=> $a['total'];
				}

				return strcmp( $a['code'], $b['code'] );
			}
		);

		return $reasons;
	}

	/**
	 * Escape text for HTML (the same characters as esc_html()).
	 *
	 * @param string $text Text.
	 */
	private static function escape( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}
}
