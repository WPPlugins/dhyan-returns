<?php
/**
 * Maps a source record to an import plan (pure).
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Import;

use DateTimeImmutable;
use DateTimeZone;
use DhyanSoftware\Returns\Domain\RequestType;
use DhyanSoftware\Returns\Domain\Resolution;
use DhyanSoftware\Returns\Domain\Status;

defined( 'ABSPATH' ) || exit;

/**
 * Every mapping rule of the importer (M17), with no WordPress call, so it is
 * unit-tested on its own. The source has sanitized the strings already; the
 * values are still untrusted (the other plugin stored a posted form), so
 * each is checked against a format or an allow-list here.
 *
 * WP Swings → request:
 * - type: "keep the item" → `refund_only`, otherwise `return`;
 * - outcome: wallet refund methods → `store_credit`, otherwise `refund`;
 * - status: `pending` → requested; `complete` (approved there) → completed
 *   when the refund was marked processed, otherwise approved; `cancel` →
 *   cancelled; anything else is skipped;
 * - dates from the entry key (request time) and the approve / cancel times;
 * - lines: only line items of this order, product and variation from the
 *   order item (never the stored values), quantity between 1 and the
 *   ordered quantity; reason matched to the store's reason labels, the
 *   customer's subject and text as the line comment;
 * - an open request (requested, approved) is kept within what other
 *   requests on the order left (limit_to_unclaimed(), applied by the
 *   Importer with the stored requests); closed ones are history.
 *
 * No money is mapped: refunds the order holds are listed in the note, not
 * recorded as refund events (they cannot be tied to the request).
 */
final class Mapper {

	public const SKIP_ORDER_MISSING  = 'order_missing';
	public const SKIP_NO_ITEMS       = 'no_items';
	public const SKIP_STATUS_UNKNOWN = 'status_unknown';
	public const SKIP_DATE_INVALID   = 'date_invalid';
	public const SKIP_EXCHANGE       = 'exchange';
	public const SKIP_CANCEL_ORDER   = 'cancel_order';

	/** An open request whose items are all in other requests (or refunded) already. */
	public const SKIP_ALREADY_REQUESTED = 'already_requested';

	/** Reasons a line is not taken over. */
	public const LINE_NOT_IN_ORDER      = 'not_in_order';
	public const LINE_QUANTITY          = 'quantity';
	public const LINE_DUPLICATE         = 'duplicate';
	public const LINE_ALREADY_REQUESTED = 'already_requested';

	/** Refund methods of the other plugin that pay into a wallet. */
	public const WALLET_METHODS = array( 'wallet_method', 'terrawallet' );

	/** Longest line comment (the portal's limit). */
	public const COMMENT_MAX = 1000;

	/** Earliest request date accepted (2000-01-01 UTC). */
	private const EARLIEST = 946684800;

	/** Clock skew accepted for "future" dates, in seconds. */
	private const FUTURE_SLACK = 86400;

	/**
	 * Every skip reason, in display order.
	 *
	 * @return string[]
	 */
	public static function skip_reasons(): array {
		return array(
			self::SKIP_EXCHANGE,
			self::SKIP_CANCEL_ORDER,
			self::SKIP_ORDER_MISSING,
			self::SKIP_NO_ITEMS,
			self::SKIP_STATUS_UNKNOWN,
			self::SKIP_DATE_INVALID,
			self::SKIP_ALREADY_REQUESTED,
		);
	}

	/**
	 * The plan for one record.
	 *
	 * @param array<string, mixed>                           $record  Record from a source.
	 * @param string                                         $source  Source ID.
	 * @param array<int, array{code: string, label: string}> $reasons The store's return reasons.
	 * @param DateTimeImmutable                              $now     Current time.
	 */
	public static function map( array $record, string $source, array $reasons, DateTimeImmutable $now ): ImportPlan {
		$order_id = is_int( $record['order_id'] ?? null ) ? $record['order_id'] : 0;
		$kind     = is_string( $record['kind'] ?? null ) ? $record['kind'] : '';

		if ( 'exchange' === $kind ) {
			return ImportPlan::skipped( self::SKIP_EXCHANGE, $order_id, $source );
		}
		if ( 'cancel_order' === $kind ) {
			return ImportPlan::skipped( self::SKIP_CANCEL_ORDER, $order_id, $source );
		}

		$order = is_array( $record['order'] ?? null ) ? $record['order'] : null;
		if ( 'request' !== $kind || $order_id < 1 || null === $order ) {
			return ImportPlan::skipped( self::SKIP_ORDER_MISSING, $order_id, $source );
		}

		$entry = is_array( $record['entry'] ?? null ) ? $record['entry'] : array();
		$key   = is_string( $record['key'] ?? null ) ? $record['key'] : '';

		$created = self::time( $key, $now );
		if ( null === $created ) {
			return ImportPlan::skipped( self::SKIP_DATE_INVALID, $order_id, $source );
		}

		$refund_done = true === ( $record['refund_done'] ?? false );
		$status      = self::status( self::text( $entry, 'status' ), $refund_done );
		if ( '' === $status ) {
			return ImportPlan::skipped( self::SKIP_STATUS_UNKNOWN, $order_id, $source );
		}

		$lines = self::lines( $entry, is_array( $order['items'] ?? null ) ? $order['items'] : array(), $reasons );
		if ( array() === $lines['items'] ) {
			return ImportPlan::skipped( self::SKIP_NO_ITEMS, $order_id, $source );
		}

		$keep_item = true === ( $record['keep_item'] ?? false );

		$plan                 = new ImportPlan();
		$plan->source         = $source;
		$plan->key            = self::key( $source, $order_id, $key );
		$plan->order_id       = $order_id;
		$plan->type           = $keep_item ? RequestType::REFUND_ONLY : RequestType::POLICY_RETURN;
		$plan->status         = $status;
		$plan->resolution     = in_array( self::text( $entry, 'refund_method' ), self::WALLET_METHODS, true ) ? Resolution::STORE_CREDIT : Resolution::REFUND;
		$plan->customer_id    = max( 0, is_int( $order['customer_id'] ?? null ) ? $order['customer_id'] : 0 );
		$plan->customer_email = substr( is_string( $order['billing_email'] ?? null ) ? $order['billing_email'] : '', 0, 190 );
		$plan->currency       = self::currency( $order['currency'] ?? '' );
		$plan->created_at     = $created;
		$plan->items          = $lines['items'];
		$plan->available      = $lines['available'];

		$approved = self::later_time( self::text( $entry, 'approve_date' ), $created, $now );
		$cancel   = self::later_time( self::text( $entry, 'cancel_date' ), $created, $now );
		if ( Status::CANCELLED === $status ) {
			$plan->updated_at = $cancel ?? $created;
			$plan->closed_at  = $plan->updated_at;
		} elseif ( Status::REQUESTED === $status ) {
			$plan->updated_at = $created;
		} else {
			$plan->updated_at = $approved ?? $created;
			$plan->closed_at  = Status::COMPLETED === $status ? $plan->updated_at : null;
		}

		$plan->facts = array(
			'amount'        => self::amount( self::text( $entry, 'amount' ) ),
			'shipping'      => self::amount( self::text( $entry, 'shipping_price' ) ),
			'refund_method' => self::text( $entry, 'refund_method' ),
			'refund_done'   => $refund_done,
			'keep_item'     => $keep_item,
			'refunds'       => self::refunds( $order['refunds'] ?? array() ),
			'attachments'   => self::strings( $record['attachments'] ?? array() ),
			'dropped'       => $lines['dropped'],
			'clamped'       => $lines['clamped'],
			'claimed'       => array(),
		);

		return $plan;
	}

	/**
	 * Keep an OPEN imported request (requested or approved) within what the
	 * order still allows: per line, the quantity ordered minus the quantity
	 * refunded minus the quantity in other requests that are neither
	 * rejected nor cancelled (ItemRepository::quantities_requested(), the
	 * same sum the eligibility rules use). A line is reduced (`claimed` in
	 * the facts) or dropped; a request left without a line is skipped with
	 * SKIP_ALREADY_REQUESTED. Completed and cancelled requests are history
	 * and are imported as they are.
	 *
	 * @param ImportPlan      $plan    Plan (changed in place).
	 * @param array<int, int> $claimed Order item ID => quantity in other requests.
	 */
	public static function limit_to_unclaimed( ImportPlan $plan, array $claimed ): void {
		if ( ! $plan->imports() || ! in_array( $plan->status, array( Status::REQUESTED, Status::APPROVED ), true ) ) {
			return;
		}

		$items = array();
		foreach ( $plan->items as $line ) {
			$item_id = $line['order_item_id'];
			$left    = max( 0, ( $plan->available[ $item_id ] ?? $line['qty'] ) - max( 0, (int) ( $claimed[ $item_id ] ?? 0 ) ) );
			if ( $left < 1 ) {
				$plan->facts['dropped'][] = array(
					'item_id' => (string) $item_id,
					'reason'  => self::LINE_ALREADY_REQUESTED,
				);
				continue;
			}
			if ( $line['qty'] > $left ) {
				$plan->facts['claimed'][ $item_id ] = $left;
				$line['qty']                        = $left;
			}
			$items[] = $line;
		}

		$plan->items = $items;
		if ( array() === $items ) {
			$plan->skip = self::SKIP_ALREADY_REQUESTED;
		}
	}

	/**
	 * The import key of an entry. Deterministic, so a second run finds the
	 * request of the first.
	 *
	 * @param string $source    Source ID.
	 * @param int    $order_id  Order ID.
	 * @param string $entry_key Key of the entry in the source.
	 */
	public static function key( string $source, int $order_id, string $entry_key ): string {
		return $source . ':' . $order_id . ':' . $entry_key;
	}

	/**
	 * Our status for the other plugin's.
	 *
	 * @param string $status      Its status.
	 * @param bool   $refund_done Whether it marked the refund processed.
	 */
	public static function status( string $status, bool $refund_done ): string {
		switch ( $status ) {
			case 'pending':
				return Status::REQUESTED;
			case 'complete':
				return $refund_done ? Status::COMPLETED : Status::APPROVED;
			case 'cancel':
				return Status::CANCELLED;
			default:
				return '';
		}
	}

	/**
	 * A Unix time between 2000-01-01 and tomorrow, or null.
	 *
	 * @param string            $value Digits.
	 * @param DateTimeImmutable $now   Current time.
	 */
	public static function time( string $value, DateTimeImmutable $now ): ?DateTimeImmutable {
		if ( 1 !== preg_match( '/^[1-9]\d{8,10}\z/', $value ) ) {
			return null;
		}
		$time = (int) $value;
		if ( $time < self::EARLIEST || $time > $now->getTimestamp() + self::FUTURE_SLACK ) {
			return null;
		}

		return ( new DateTimeImmutable( '@' . $time ) )->setTimezone( new DateTimeZone( 'UTC' ) );
	}

	/**
	 * A valid time not before the request, or null.
	 *
	 * @param string            $value   Digits.
	 * @param DateTimeImmutable $created Request time.
	 * @param DateTimeImmutable $now     Current time.
	 */
	private static function later_time( string $value, DateTimeImmutable $created, DateTimeImmutable $now ): ?DateTimeImmutable {
		$time = self::time( $value, $now );

		return null !== $time && $time >= $created ? $time : null;
	}

	/**
	 * The lines: only items of this order, 1 ≤ qty ≤ ordered, no item twice.
	 *
	 * @param array<string, mixed>                           $entry   Entry.
	 * @param array<mixed>                                   $items   Order line items by ID.
	 * @param array<int, array{code: string, label: string}> $reasons Store reasons.
	 * @return array{items: array<int, array{order_item_id: int, product_id: int, variation_id: int, qty: int, reason_code: string, comment: string}>, dropped: array<int, array{item_id: string, reason: string}>, clamped: array<int, int>, available: array<int, int>}
	 */
	private static function lines( array $entry, array $items, array $reasons ): array {
		$code    = self::reason_code( self::text( $entry, 'subject' ), $reasons );
		$comment = self::comment( self::text( $entry, 'subject' ), self::text( $entry, 'reason' ) );

		$result = array(
			'items'     => array(),
			'dropped'   => array(),
			'clamped'   => array(),
			'available' => array(),
		);
		$seen   = array();

		foreach ( is_array( $entry['products'] ?? null ) ? $entry['products'] : array() as $product ) {
			$raw_id = is_array( $product ) && is_string( $product['item_id'] ?? null ) ? $product['item_id'] : '';
			$raw_id = substr( $raw_id, 0, 20 );
			$raw_qt = is_array( $product ) && is_string( $product['qty'] ?? null ) ? $product['qty'] : '';

			$item_id = 1 === preg_match( '/^[1-9]\d{0,18}\z/', $raw_id ) ? (int) $raw_id : 0;
			$item    = $item_id > 0 && is_array( $items[ $item_id ] ?? null ) ? $items[ $item_id ] : null;
			if ( null === $item ) {
				$result['dropped'][] = array(
					'item_id' => $raw_id,
					'reason'  => self::LINE_NOT_IN_ORDER,
				);
				continue;
			}
			if ( isset( $seen[ $item_id ] ) ) {
				$result['dropped'][] = array(
					'item_id' => (string) $item_id,
					'reason'  => self::LINE_DUPLICATE,
				);
				continue;
			}

			$ordered = is_int( $item['qty'] ?? null ) ? $item['qty'] : 0;
			$qty     = 1 === preg_match( '/^\d{1,9}\z/', $raw_qt ) ? (int) $raw_qt : 0;
			if ( $qty < 1 || $ordered < 1 ) {
				$result['dropped'][] = array(
					'item_id' => (string) $item_id,
					'reason'  => self::LINE_QUANTITY,
				);
				continue;
			}
			if ( $qty > $ordered ) {
				$result['clamped'][ $item_id ] = $ordered;
				$qty                           = $ordered;
			}

			$refunded                        = is_int( $item['refunded'] ?? null ) ? max( 0, $item['refunded'] ) : 0;
			$result['available'][ $item_id ] = max( 0, $ordered - $refunded );
			$seen[ $item_id ]                = true;
			$result['items'][]               = array(
				'order_item_id' => $item_id,
				'product_id'    => max( 0, is_int( $item['product_id'] ?? null ) ? $item['product_id'] : 0 ),
				'variation_id'  => max( 0, is_int( $item['variation_id'] ?? null ) ? $item['variation_id'] : 0 ),
				'qty'           => $qty,
				'reason_code'   => $code,
				'comment'       => $comment,
			);
		}

		return $result;
	}

	/**
	 * The store's reason code whose label equals the subject (ignoring case
	 * and outer spaces); '' when none does.
	 *
	 * @param string                                         $subject Subject.
	 * @param array<int, array{code: string, label: string}> $reasons Store reasons.
	 */
	public static function reason_code( string $subject, array $reasons ): string {
		$wanted = self::fold( $subject );
		if ( '' === $wanted ) {
			return '';
		}
		foreach ( $reasons as $reason ) {
			if ( self::fold( $reason['label'] ) === $wanted && 1 === preg_match( '/^[a-z0-9_-]{1,64}\z/', $reason['code'] ) ) {
				return $reason['code'];
			}
		}

		return '';
	}

	/**
	 * Subject and text as one comment, at most COMMENT_MAX characters.
	 *
	 * @param string $subject Subject.
	 * @param string $reason  Customer text.
	 */
	public static function comment( string $subject, string $reason ): string {
		$text = trim( implode( "\n", array_filter( array( trim( $subject ), trim( $reason ) ), static fn( string $part ): bool => '' !== $part ) ) );

		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, self::COMMENT_MAX, 'UTF-8' ) : substr( $text, 0, self::COMMENT_MAX );
	}

	/**
	 * A decimal amount as stored ('' when not a plain non-negative number).
	 *
	 * @param string $value Value.
	 */
	public static function amount( string $value ): string {
		return 1 === preg_match( '/^\d{1,12}(?:\.\d{1,6})?\z/', $value ) ? $value : '';
	}

	/**
	 * An ISO 4217 code or ''.
	 *
	 * @param mixed $value Value.
	 */
	private static function currency( $value ): string {
		return is_string( $value ) && 1 === preg_match( '/^[A-Z]{3}\z/', $value ) ? $value : '';
	}

	/**
	 * The order's refunds as the source read them.
	 *
	 * @param mixed $value Refunds.
	 * @return array<int, array{id: int, amount: string, time: int}>
	 */
	private static function refunds( $value ): array {
		$refunds = array();
		foreach ( is_array( $value ) ? $value : array() as $refund ) {
			if ( is_array( $refund ) && is_int( $refund['id'] ?? null ) && $refund['id'] > 0 ) {
				$refunds[] = array(
					'id'     => $refund['id'],
					'amount' => self::amount( is_string( $refund['amount'] ?? null ) ? $refund['amount'] : '' ),
					'time'   => is_int( $refund['time'] ?? null ) ? max( 0, $refund['time'] ) : 0,
				);
			}
		}

		return $refunds;
	}

	/**
	 * Strings of a list.
	 *
	 * @param mixed $value List.
	 * @return string[]
	 */
	private static function strings( $value ): array {
		return array_values( array_filter( is_array( $value ) ? $value : array(), static fn( $item ): bool => is_string( $item ) && '' !== $item ) );
	}

	/**
	 * A string field of the entry ('' when missing).
	 *
	 * @param array<string, mixed> $entry Entry.
	 * @param string               $key   Field.
	 */
	private static function text( array $entry, string $key ): string {
		return is_string( $entry[ $key ] ?? null ) ? $entry[ $key ] : '';
	}

	/**
	 * Text for a case-insensitive comparison.
	 *
	 * @param string $text Text.
	 */
	private static function fold( string $text ): string {
		$text = trim( $text );

		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
	}
}
