<?php
/**
 * Reads the return requests of "Return Refund and Exchange for WooCommerce" by WP Swings.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Import;

defined( 'ABSPATH' ) || exit;

/**
 * Source "Return Refund and Exchange for WooCommerce" by WP Swings (slug
 * `woo-refund-and-exchange-lite`; storage read in its 4.7.0 source).
 *
 * That plugin keeps everything in order meta, written through the order
 * object when HPOS is on and as post meta otherwise; both are read here
 * through `WC_Order::get_meta()`, so every storage mode works. Its code is
 * never called (it may be inactive or removed).
 *
 * - `wps_rma_return_product`: `array<unix time, entry>`, at most one entry
 *   per order (the plugin replaces older ones). The entry is the posted
 *   request form with `products` rebuilt from the order (`item_id`,
 *   `product_id`, `variation_id`, `qty`, `price`), plus `subject`, `reason`,
 *   `amount`, `refund_method`, `shipping_price`, `status`
 *   (`pending` / `complete` / `cancel`), `approve_date`, `cancel_date`.
 *   "complete" means approved; the refund itself is marked by
 *   `wps_rma_left_amount_done` = `yes`.
 * - `wps_rma_keep_item` = `yes`: refund without returning the item.
 * - `wps_rma_return_attachment`: `array<'d-m-Y', {files: string[], status}>`.
 * - `wps_wrma_exchange_product` (exchange requests) and
 *   `wps_rma_cancel_req_date` (order cancellation requests) come from a
 *   version of that plugin with more features; they are read only to be
 *   counted, never imported.
 *
 * Never read: the bank details the customer typed (their own meta key),
 * the order messages, and every other posted value of the form (for example
 * the order key) beyond the ones listed above.
 *
 * The plugin also moves orders to its own statuses (`wc-return-requested`,
 * `wc-return-approved`, `wc-return-cancelled`), which WooCommerce no longer
 * knows once it is deactivated, so the order lookup names them explicitly.
 * Naming them is enough for HPOS; the posts storage also needs them
 * registered while the lookup runs (see `query()`).
 */
final class WpsRmaSource implements SourceInterface {

	public const ID = 'wps_rma';

	public const RETURN_KEY = 'wps_rma_return_product';

	public const EXCHANGE_KEY = 'wps_wrma_exchange_product';

	public const CANCEL_KEY = 'wps_rma_cancel_req_date';

	public const KEEP_ITEM_KEY = 'wps_rma_keep_item';

	public const REFUND_DONE_KEY = 'wps_rma_left_amount_done';

	public const ATTACHMENT_KEY = 'wps_rma_return_attachment';

	/** Order statuses the other plugin registers. */
	public const OWN_STATUSES = array( 'wc-return-requested', 'wc-return-approved', 'wc-return-cancelled' );

	/** Meta key read per stream, and the kind of its records. */
	private const STREAMS = array(
		self::RETURN_KEY   => 'request',
		self::EXCHANGE_KEY => 'exchange',
		self::CANCEL_KEY   => 'cancel_order',
	);

	/** Longest file name kept for the note. */
	private const FILE_NAME_MAX = 120;

	/** Most file names kept per order. */
	private const FILES_MAX = 20;

	/**
	 * Stable ID.
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * Name of the other plugin.
	 */
	public function label(): string {
		return __( 'WP Swings Return Refund and Exchange', 'dhyan-returns' );
	}

	/**
	 * Orders holding any of the three keys (an order with two of them counts twice).
	 */
	public function count(): int {
		$total = 0;
		foreach ( array_keys( self::STREAMS ) as $key ) {
			$result = self::query(
				self::query_args( $key ) + array(
					'limit'    => 1,
					'paginate' => true,
				)
			);
			if ( is_object( $result ) && isset( $result->total ) ) {
				$total += (int) $result->total;
			}
		}

		return $total;
	}

	/**
	 * The next records: up to `$limit` orders per call, stream by stream
	 * (a stream read to the end hands over to the next one in the same call),
	 * oldest order ID first. Cursor explains how orders trashed or added
	 * during a run are handled.
	 *
	 * @param array<string, mixed> $cursor Where the previous batch stopped (Cursor).
	 * @param int                  $limit  Orders per batch.
	 * @return array{records: array<int, array<string, mixed>>, cursor: array{stream: int, offset: int, last_id: int}, done: bool}
	 */
	public function batch( array $cursor, int $limit ): array {
		$keys = array_keys( self::STREAMS );
		$page = Cursor::next(
			static function ( int $stream, int $offset, int $size ) use ( $keys ): array {
				return self::ids(
					self::query(
						self::query_args( $keys[ $stream ] ) + array(
							'limit'  => $size,
							'offset' => $offset,
							'return' => 'ids',
						)
					)
				);
			},
			count( $keys ),
			$cursor,
			$limit
		);

		$records = array();
		foreach ( $page['ids'] as $hit ) {
			foreach ( $this->records( $hit['id'], $keys[ $hit['stream'] ] ) as $record ) {
				$records[] = $record;
			}
		}

		return array(
			'records' => $records,
			'cursor'  => $page['cursor'],
			'done'    => $page['done'],
		);
	}

	/**
	 * Every order status to search: WooCommerce's (as registered now) and
	 * the other plugin's three, which stay on its orders after it is
	 * deactivated.
	 *
	 * @return string[]
	 */
	public static function statuses(): array {
		return array_values( array_unique( array_merge( array_keys( wc_get_order_statuses() ), self::OWN_STATUSES ) ) );
	}

	/**
	 * The `wc_get_orders()` arguments of one stream.
	 *
	 * `meta_key` alone, which both order storages support (HPOS turns it into
	 * its meta query; the posts storage passes it to WP_Query). A
	 * `meta_query` argument would not do: the posts storage ignores it and
	 * would list every order. The meta key is indexed in both storages, and
	 * the lookup runs only on the merchant's import, 50 orders per batch.
	 * Oldest order ID first, so orders created during an import come last.
	 *
	 * @param string $key Meta key.
	 * @return array<string, mixed>
	 */
	private static function query_args( string $key ): array {
		return array(
			'type'     => 'shop_order',
			'status'   => self::statuses(),
			'meta_key' => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Indexed in both order storages; the merchant's import only, 50 orders per batch (see above).
			'orderby'  => 'ID',
			'order'    => 'ASC',
		);
	}

	/**
	 * `wc_get_orders()` with the other plugin's statuses known to WordPress.
	 *
	 * The posts storage queries through WP_Query, which silently drops a
	 * status that is not registered: with the other plugin deactivated, its
	 * orders would be missed without a word. Each status nobody registered is
	 * registered for this one query and removed again, so nothing else on the
	 * request sees it. Nothing is stored.
	 *
	 * @param array<string, mixed> $args Query arguments.
	 * @return mixed
	 */
	private static function query( array $args ) {
		global $wp_post_statuses;

		$added = array();
		foreach ( self::OWN_STATUSES as $status ) {
			if ( null === get_post_status_object( $status ) ) {
				register_post_status( $status, array( 'internal' => true ) );
				$added[] = $status;
			}
		}

		try {
			return wc_get_orders( $args );
		} finally {
			foreach ( $added as $status ) {
				unset( $wp_post_statuses[ $status ] );
			}
		}
	}

	/**
	 * Order IDs from a `wc_get_orders()` result with `return` = `ids`.
	 *
	 * @param mixed $result Result.
	 * @return int[]
	 */
	private static function ids( $result ): array {
		$ids = array();
		foreach ( is_array( $result ) ? $result : array() as $id ) {
			if ( is_int( $id ) || ( is_string( $id ) && 1 === preg_match( '/^\d+\z/', $id ) ) ) {
				$ids[] = (int) $id;
			}
		}

		return $ids;
	}

	/**
	 * The records of one order for one stream.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $key      Meta key of the stream.
	 * @return array<int, array<string, mixed>>
	 */
	private function records( int $order_id, string $key ): array {
		$kind  = self::STREAMS[ $key ];
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			// Counted under the stream's own reason (an exchange stays an exchange), "order missing" for requests.
			return array( self::record( $kind, $order_id, null, '', array(), false, false, array() ) );
		}

		$value = $order->get_meta( $key, true );

		if ( 'cancel_order' === $kind ) {
			return '' === $value || null === $value || array() === $value ? array() : array( self::record( $kind, $order_id, null, '', array(), false, false, array() ) );
		}

		if ( ! is_array( $value ) || array() === $value ) {
			return array();
		}

		if ( 'exchange' === $kind ) {
			$records = array();
			foreach ( array_keys( $value ) as $entry_key ) {
				$records[] = self::record( $kind, $order_id, null, self::key_text( $entry_key ), array(), false, false, array() );
			}

			return $records;
		}

		$snapshot    = self::snapshot( $order );
		$keep_item   = 'yes' === $order->get_meta( self::KEEP_ITEM_KEY, true );
		$refund_done = 'yes' === $order->get_meta( self::REFUND_DONE_KEY, true );
		$attachments = self::attachments( $order->get_meta( self::ATTACHMENT_KEY, true ) );

		$records = array();
		foreach ( $value as $entry_key => $entry ) {
			$records[] = self::record( $kind, $order_id, $snapshot, self::key_text( $entry_key ), self::entry( $entry ), $keep_item, $refund_done, $attachments );
		}

		return $records;
	}

	/**
	 * One record.
	 *
	 * @param string                    $kind        Kind.
	 * @param int                       $order_id    Order ID.
	 * @param array<string, mixed>|null $order       Order snapshot.
	 * @param string                    $key         Entry key.
	 * @param array<string, mixed>      $entry       Entry values.
	 * @param bool                      $keep_item   Refund without return.
	 * @param bool                      $refund_done Refund processed.
	 * @param string[]                  $attachments File names.
	 * @return array<string, mixed>
	 */
	private static function record( string $kind, int $order_id, ?array $order, string $key, array $entry, bool $keep_item, bool $refund_done, array $attachments ): array {
		return array(
			'kind'        => $kind,
			'order_id'    => $order_id,
			'order'       => $order,
			'key'         => $key,
			'entry'       => $entry,
			'keep_item'   => $keep_item,
			'refund_done' => $refund_done,
			'attachments' => $attachments,
		);
	}

	/**
	 * The entry key as text (the other plugin uses the request time).
	 *
	 * @param int|string $key Array key.
	 */
	private static function key_text( $key ): string {
		return substr( sanitize_text_field( (string) $key ), 0, 32 );
	}

	/**
	 * The values the importer uses from one request entry, sanitized; every
	 * other posted value is dropped here.
	 *
	 * @param mixed $entry Entry as stored.
	 * @return array<string, mixed>
	 */
	private static function entry( $entry ): array {
		if ( ! is_array( $entry ) ) {
			return array();
		}

		$products = array();
		foreach ( is_array( $entry['products'] ?? null ) ? $entry['products'] : array() as $product ) {
			if ( ! is_array( $product ) ) {
				continue;
			}
			$products[] = array(
				'item_id' => self::scalar_text( $product['item_id'] ?? '' ),
				'qty'     => self::scalar_text( $product['qty'] ?? '' ),
			);
		}

		return array(
			'products'       => $products,
			'status'         => sanitize_key( self::scalar_text( $entry['status'] ?? '' ) ),
			'subject'        => sanitize_text_field( self::scalar_text( $entry['subject'] ?? '' ) ),
			'reason'         => sanitize_textarea_field( self::scalar_text( $entry['reason'] ?? '' ) ),
			'amount'         => self::scalar_text( $entry['amount'] ?? '' ),
			'shipping_price' => self::scalar_text( $entry['shipping_price'] ?? '' ),
			'refund_method'  => sanitize_key( self::scalar_text( $entry['refund_method'] ?? '' ) ),
			'approve_date'   => self::scalar_text( $entry['approve_date'] ?? '' ),
			'cancel_date'    => self::scalar_text( $entry['cancel_date'] ?? '' ),
		);
	}

	/**
	 * A stored scalar as trimmed text ('' for arrays and objects).
	 *
	 * @param mixed $value Value.
	 */
	private static function scalar_text( $value ): string {
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * What the Mapper needs from the order.
	 *
	 * @param \WC_Order $order Order.
	 * @return array<string, mixed>
	 */
	private static function snapshot( \WC_Order $order ): array {
		$items = array();
		foreach ( $order->get_items( 'line_item' ) as $item_id => $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$items[ (int) $item_id ] = array(
				'product_id'   => (int) $item->get_product_id(),
				'variation_id' => (int) $item->get_variation_id(),
				'qty'          => (int) abs( (float) $item->get_quantity() ),
				// WooCommerce reports refunded quantities as negative numbers.
				'refunded'     => (int) abs( (int) $order->get_qty_refunded_for_item( (int) $item_id ) ),
			);
		}

		$refunds = array();
		foreach ( $order->get_refunds() as $refund ) {
			$created   = $refund->get_date_created();
			$refunds[] = array(
				'id'     => (int) $refund->get_id(),
				'amount' => (string) wc_format_decimal( (string) $refund->get_amount(), wc_get_price_decimals() ),
				'time'   => null === $created ? 0 : (int) $created->getTimestamp(),
			);
		}

		return array(
			'currency'      => strtoupper( (string) $order->get_currency() ),
			'customer_id'   => max( 0, (int) $order->get_customer_id() ),
			'billing_email' => sanitize_email( (string) $order->get_billing_email() ),
			'items'         => $items,
			'refunds'       => $refunds,
		);
	}

	/**
	 * File names of the order's uploads (names only; the files stay where
	 * the other plugin put them).
	 *
	 * @param mixed $value `wps_rma_return_attachment` as stored.
	 * @return string[]
	 */
	private static function attachments( $value ): array {
		$names = array();
		foreach ( is_array( $value ) ? $value : array() as $entry ) {
			foreach ( is_array( $entry ) && is_array( $entry['files'] ?? null ) ? $entry['files'] : array() as $file ) {
				$name = is_string( $file ) ? sanitize_text_field( wp_basename( $file ) ) : '';
				if ( '' !== $name && count( $names ) < self::FILES_MAX ) {
					$names[] = substr( $name, 0, self::FILE_NAME_MAX );
				}
			}
		}

		return array_values( array_unique( $names ) );
	}
}
