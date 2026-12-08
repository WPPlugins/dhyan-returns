<?php
/**
 * Storage for request items.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Persistence;

use DhyanSoftware\Returns\Domain\RequestEvent;
use DhyanSoftware\Returns\Domain\RequestItem;
use DhyanSoftware\Returns\Domain\RowFormat;
use DhyanSoftware\Returns\Domain\Status;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes `{prefix}dhyan_returns_request_items`.
 */
final class ItemRepository {

	/**
	 * Quantities read ahead by prime_quantities(), per order (this instance only).
	 *
	 * @var array<int, array<int, int>>
	 */
	private array $primed = array();

	/**
	 * Insert new items for a stored request.
	 *
	 * @param int           $request_id Request row ID.
	 * @param RequestItem[] $items      Items with ID 0.
	 * @return RequestItem[] The same items, with IDs assigned.
	 * @throws \InvalidArgumentException When the request ID is not positive or an item was already stored.
	 * @throws \RuntimeException When the database write fails.
	 */
	public function insert_many( int $request_id, array $items ): array {
		global $wpdb;

		if ( $request_id < 1 ) {
			throw new \InvalidArgumentException( 'Request ID must be positive.' );
		}

		// New items change what is requested: never answer from the read-ahead again.
		$this->primed = array();

		foreach ( $items as $item ) {
			if ( 0 !== $item->get_id() ) {
				throw new \InvalidArgumentException( 'Item is already stored.' );
			}

			$row = $item->to_row();
			unset( $row['id'] );
			$row['request_id'] = $request_id;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin's own table; $wpdb->insert() prepares the statement.
			$inserted = $wpdb->insert( Schema::table( Schema::REQUEST_ITEMS ), $row, Formats::for_row( $row ) );
			if ( false === $inserted ) {
				throw new \RuntimeException( 'Could not insert the request item.' );
			}

			$item->assign_ids( (int) $wpdb->insert_id, $request_id );
		}

		return $items;
	}

	/**
	 * Quantity requested per order item, over every request of the order that
	 * is neither rejected nor cancelled (so requested, approved, received and
	 * completed ones all count), minus the quantities those requests' own
	 * refunds recorded (their `refund` events, M6).
	 *
	 * Used to work out how much of an order line can still be requested.
	 * WooCommerce already counts a refunded quantity as refunded, so a
	 * request's refunded units are not counted a second time here. A refund
	 * made by hand in WooCommerce for an item that also has an open request is
	 * still counted twice (once as refunded, once as requested); that errs on
	 * the side of offering less, never more.
	 *
	 * One query: the item sums and the refund events of the order (UNION ALL).
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @return array<int, int> Order item ID => quantity (only items with a request).
	 */
	public function quantities_requested( int $order_id ): array {
		if ( $order_id < 1 ) {
			return array();
		}

		if ( array_key_exists( $order_id, $this->primed ) ) {
			return $this->primed[ $order_id ];
		}

		return self::read_quantities( array( $order_id ) )[ $order_id ] ?? array();
	}

	/**
	 * Read the requested quantities of several orders with one query, so a
	 * list of orders does not cost one query per order. Only this instance
	 * answers from the read-ahead, and only until it inserts items; the
	 * portal uses a fresh instance per page view.
	 *
	 * @param int[] $order_ids WooCommerce order IDs (at most 100 are read).
	 */
	public function prime_quantities( array $order_ids ): void {
		$ids = array();
		foreach ( $order_ids as $order_id ) {
			$order_id = (int) $order_id;
			if ( $order_id > 0 ) {
				$ids[ $order_id ] = $order_id;
			}
		}
		$ids = array_slice( array_values( $ids ), 0, 100 );
		if ( array() === $ids ) {
			return;
		}

		$read = self::read_quantities( $ids );
		foreach ( $ids as $id ) {
			$this->primed[ $id ] = $read[ $id ] ?? array();
		}
	}

	/**
	 * Requested quantities of up to 100 orders in one query: item sums of the
	 * requests that are neither rejected nor cancelled, minus the quantities
	 * their refund events recorded (never below 0).
	 *
	 * @param int[] $ids Order IDs (positive, unique, at most 100).
	 * @return array<int, array<int, int>> Order ID => order item ID => quantity.
	 */
	private static function read_quantities( array $ids ): array {
		global $wpdb;

		$requests = Schema::table( Schema::REQUESTS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin's own tables; the sums must never be stale, so they are not cached.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT %s AS kind, r.order_id AS order_id, i.order_item_id AS order_item_id, SUM( i.qty ) AS qty, NULL AS data FROM %i AS i INNER JOIN %i AS r ON r.id = i.request_id WHERE r.order_id IN ( ' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' ) AND r.status NOT IN ( %s, %s ) GROUP BY r.order_id, i.order_item_id'
				. ' UNION ALL SELECT %s AS kind, r.order_id AS order_id, 0 AS order_item_id, 0 AS qty, e.data AS data FROM %i AS e INNER JOIN %i AS r ON r.id = e.request_id WHERE r.order_id IN ( ' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' ) AND r.status NOT IN ( %s, %s ) AND e.type = %s',
				array_merge(
					array( 'item', Schema::table( Schema::REQUEST_ITEMS ), $requests ),
					$ids,
					array( Status::REJECTED, Status::CANCELLED, 'refund', Schema::table( Schema::EVENTS ), $requests ),
					$ids,
					array( Status::REJECTED, Status::CANCELLED, RequestEvent::TYPE_REFUND )
				)
			),
			ARRAY_A
		);

		$requested = array();
		$refunded  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$order_id = (int) $row['order_id'];
			if ( 'item' === $row['kind'] ) {
				$requested[ $order_id ][ (int) $row['order_item_id'] ] = (int) $row['qty'];
				continue;
			}

			$data  = RowFormat::data( $row, 'data' );
			$lines = is_array( $data['lines'] ?? null ) ? $data['lines'] : array();
			foreach ( $lines as $item_id => $qty ) {
				if ( (int) $item_id > 0 && is_int( $qty ) && $qty > 0 ) {
					$refunded[ $order_id ][ (int) $item_id ] = ( $refunded[ $order_id ][ (int) $item_id ] ?? 0 ) + $qty;
				}
			}
		}

		foreach ( $requested as $order_id => $items ) {
			foreach ( $items as $item_id => $qty ) {
				$requested[ $order_id ][ $item_id ] = max( 0, $qty - ( $refunded[ $order_id ][ $item_id ] ?? 0 ) );
			}
		}

		return $requested;
	}

	/**
	 * Items of a request, in insertion order.
	 *
	 * @param int $request_id Request row ID.
	 * @return RequestItem[]
	 */
	public function find_by_request( int $request_id ): array {
		return $this->find_by_requests( array( $request_id ) )[ $request_id ] ?? array();
	}

	/**
	 * Items of several requests with one query (the CSV export reads a batch
	 * at a time, M16), each request's items in insertion order.
	 *
	 * @param int[] $request_ids Request row IDs (at most 500 are read).
	 * @return array<int, RequestItem[]> Request ID => items (requests without items are left out).
	 */
	public function find_by_requests( array $request_ids ): array {
		global $wpdb;

		$ids = array_slice( self::positive_ids( $request_ids ), 0, 500 );
		if ( array() === $ids ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin's own table; list reads are not cached so they never go stale.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE request_id IN ( ' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' ) ORDER BY request_id ASC, id ASC',
				array_merge( array( Schema::table( Schema::REQUEST_ITEMS ) ), $ids )
			),
			ARRAY_A
		);

		$items = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( is_array( $row ) ) {
				$item = RequestItem::from_row( $row );

				$items[ $item->get_request_id() ][] = $item;
			}
		}

		return $items;
	}

	/**
	 * Replace the customer comment of some lines of a request (privacy
	 * anonymisation, M11). Only lines of that request are changed.
	 *
	 * @param int    $request_id Request row ID.
	 * @param int[]  $item_ids   Item row IDs (at most 1000 are used).
	 * @param string $comment    New text.
	 * @return int Number of lines changed.
	 * @throws \RuntimeException When the database write fails.
	 */
	public function replace_comments( int $request_id, array $item_ids, string $comment ): int {
		global $wpdb;

		$ids = self::positive_ids( $item_ids );
		if ( $request_id < 1 || array() === $ids ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin's own table; item rows are not cached.
		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET comment = %s WHERE request_id = %d AND id IN ( ' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' )',
				array_merge( array( Schema::table( Schema::REQUEST_ITEMS ), $comment, $request_id ), $ids )
			)
		);
		if ( false === $updated ) {
			throw new \RuntimeException( 'Could not anonymise the request items.' );
		}

		return (int) $updated;
	}

	/**
	 * Unique positive IDs, at most 1000.
	 *
	 * @param int[] $values IDs.
	 * @return int[]
	 */
	private static function positive_ids( array $values ): array {
		$ids = array();
		foreach ( $values as $value ) {
			$value = (int) $value;
			if ( $value > 0 ) {
				$ids[ $value ] = $value;
			}
		}

		return array_slice( array_values( $ids ), 0, 1000 );
	}
}
