<?php
/**
 * CSV export of return requests.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Admin;

use DhyanSoftware\Returns\Access\Capability;
use DhyanSoftware\Returns\Domain\RequestEvent;
use DhyanSoftware\Returns\Domain\RequestItem;
use DhyanSoftware\Returns\Domain\ReturnRequest;
use DhyanSoftware\Returns\Persistence\EventRepository;
use DhyanSoftware\Returns\Persistence\ItemRepository;
use DhyanSoftware\Returns\Persistence\RequestRepository;
use DhyanSoftware\Returns\Portal\Labels;
use DhyanSoftware\Returns\Settings\SettingsStore;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce → Returns → Export to CSV (M16). The form (ExportScreen) posts
 * to `admin-post.php?action=dhyan_returns_export`; this handler checks the
 * capability, then the nonce, and streams the file.
 *
 * Streaming: newest first, 100 requests per batch with a keyset cursor
 * (created date + ID, so a request created during the export is never
 * repeated or skipped). Per batch: one query for the requests, one for their
 * items, one for their refund and credit events, and the orders through
 * `wc_get_orders()`. Every line is written to the output at once; after each
 * batch the output is flushed and, when the object cache supports it, its
 * in-memory copy is dropped, so memory stays flat however many requests
 * there are.
 *
 * Never in the file: guest tokens, IP addresses, notes and messages, item
 * comments, the request's internal data, the customer ID. The customer email
 * only when the merchant ticks the box. Every cell passes the formula guard
 * (CsvCell).
 */
final class CsvExport {

	public const ACTION = 'dhyan_returns_export';

	/** Nonce action (field `_wpnonce`). */
	public const NONCE = 'dhyan_returns_export';

	/**
	 * Request repository.
	 *
	 * @var RequestRepository
	 */
	private RequestRepository $requests;

	/**
	 * Item repository.
	 *
	 * @var ItemRepository
	 */
	private ItemRepository $items;

	/**
	 * Event repository.
	 *
	 * @var EventRepository
	 */
	private EventRepository $events;

	/**
	 * Constructor.
	 *
	 * @param RequestRepository|null $requests Request repository.
	 * @param ItemRepository|null    $items    Item repository.
	 * @param EventRepository|null   $events   Event repository.
	 */
	public function __construct( ?RequestRepository $requests = null, ?ItemRepository $items = null, ?EventRepository $events = null ) {
		$this->requests = $requests ?? new RequestRepository();
		$this->items    = $items ?? new ItemRepository();
		$this->events   = $events ?? new EventRepository();
	}

	/**
	 * Add the admin-post handler (logged-in users only; no `nopriv` handler).
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'dispatch' ) );
	}

	/**
	 * `admin_post_dhyan_returns_export`: capability, then the nonce, then the file.
	 */
	public static function dispatch(): void {
		if ( ! Capability::current_user_can_manage() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to export return requests.', 'dhyan-returns' ), '', array( 'response' => 403 ) );
		}

		// The form posts; a link never exports (the same rule as the other admin-post handlers).
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'POST' !== $method ) {
			wp_die( esc_html__( 'This action needs a form submission.', 'dhyan-returns' ), '', array( 'response' => 405 ) );
		}

		// Dies with 403 ("The link you followed has expired") on a missing or wrong nonce.
		check_admin_referer( self::NONCE );

		$input = array();
		foreach ( ExportQuery::KEYS as $key ) {
			$input[ $key ] = isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
		}
		$query = ExportQuery::from_input( $input, wp_timezone() );

		// Drop anything already buffered (a stray notice must not end up in the file).
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		if ( function_exists( 'wc_set_time_limit' ) ) {
			wc_set_time_limit( 0 );
		}

		nocache_headers();
		// The file holds customer data: never stored by a cache, on every WordPress version (6.6's nocache_headers() has no "no-store").
		header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private' );
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . self::file_name() . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Referrer-Policy: no-referrer' );

		( new self() )->stream(
			$query,
			static function ( string $chunk ): void {
				file_put_contents( 'php://output', $chunk );
				flush();
			}
		);
		exit;
	}

	/**
	 * Write the whole file through a writer (the response, or a test's collector).
	 *
	 * @param ExportQuery            $query  Filters and switches.
	 * @param callable(string): void $write  Receives the file in pieces (one batch at a time).
	 * @return int Requests written.
	 */
	public function stream( ExportQuery $query, callable $write ): int {
		$write( ( $query->with_bom() ? CsvCell::BOM : '' ) . CsvCell::line( self::columns( $query->with_email() ) ) );

		$reasons        = self::reason_labels();
		$written        = 0;
		$before_created = '';
		$before_id      = 0;

		do {
			$batch = $this->requests->list( $query->batch_filters( $before_created, $before_id ) )['items'];
			if ( array() === $batch ) {
				break;
			}

			$chunk = '';
			foreach ( $this->rows( $batch, $reasons, $query->with_email() ) as $row ) {
				$chunk .= CsvCell::line( $row );
			}
			$write( $chunk );
			$written += count( $batch );
			$full     = ExportQuery::BATCH === count( $batch );

			$last           = $batch[ count( $batch ) - 1 ];
			$before_created = self::date( $last->get_created_at() );
			$before_id      = $last->get_id();
			unset( $batch, $chunk, $last );

			if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}
		} while ( $full );

		return $written;
	}

	/**
	 * The column titles.
	 *
	 * @param bool $with_email Whether the customer email column is included.
	 * @return string[]
	 */
	public static function columns( bool $with_email ): array {
		$columns = array(
			__( 'Request', 'dhyan-returns' ),
			__( 'Order ID', 'dhyan-returns' ),
			__( 'Order number', 'dhyan-returns' ),
			__( 'Created (UTC)', 'dhyan-returns' ),
			__( 'Updated (UTC)', 'dhyan-returns' ),
			__( 'Closed (UTC)', 'dhyan-returns' ),
			__( 'Due by (UTC)', 'dhyan-returns' ),
			__( 'Status', 'dhyan-returns' ),
			__( 'Type', 'dhyan-returns' ),
			__( 'Outcome', 'dhyan-returns' ),
			__( 'Source', 'dhyan-returns' ),
			__( 'Items', 'dhyan-returns' ),
			__( 'Quantity', 'dhyan-returns' ),
			__( 'Reasons', 'dhyan-returns' ),
			__( 'Refunded', 'dhyan-returns' ),
			__( 'Currency', 'dhyan-returns' ),
			__( 'Store credit', 'dhyan-returns' ),
			__( 'Store credit currency', 'dhyan-returns' ),
		);
		if ( $with_email ) {
			$columns[] = __( 'Customer email', 'dhyan-returns' );
		}

		return $columns;
	}

	/**
	 * The rows of one batch (three reads for the whole batch, plus its orders).
	 *
	 * @param ReturnRequest[]       $batch      Requests.
	 * @param array<string, string> $reasons    Reason code => label.
	 * @param bool                  $with_email Whether to add the customer email.
	 * @return array<int, array<int, string|int>>
	 */
	public function rows( array $batch, array $reasons, bool $with_email ): array {
		$ids       = array();
		$order_ids = array();
		foreach ( $batch as $request ) {
			$ids[]                                 = $request->get_id();
			$order_ids[ $request->get_order_id() ] = $request->get_order_id();
		}

		$items  = $this->items->find_by_requests( $ids );
		$money  = $this->events->find_by_requests_and_types( $ids, array( RequestEvent::TYPE_REFUND, RequestEvent::TYPE_CREDIT ) );
		$orders = self::orders( array_values( $order_ids ) );

		$rows = array();
		foreach ( $batch as $request ) {
			$rows[] = $this->row( $request, $orders[ $request->get_order_id() ] ?? null, $items[ $request->get_id() ] ?? array(), $money[ $request->get_id() ] ?? array(), $reasons, $with_email );
		}

		return $rows;
	}

	/**
	 * One row.
	 *
	 * @param ReturnRequest         $request    Request.
	 * @param \WC_Order|null        $order      Its order (null when deleted).
	 * @param RequestItem[]         $items      Its items.
	 * @param RequestEvent[]        $money      Its refund and credit events.
	 * @param array<string, string> $reasons    Reason code => label.
	 * @param bool                  $with_email Whether to add the customer email.
	 * @return array<int, string|int>
	 */
	private function row( ReturnRequest $request, ?\WC_Order $order, array $items, array $money, array $reasons, bool $with_email ): array {
		$lines     = array();
		$labels    = array();
		$quantity  = 0;
		$no_reason = __( 'No reason given', 'dhyan-returns' );
		foreach ( $items as $item ) {
			$order_item = null !== $order ? $order->get_item( $item->get_order_item_id() ) : false;
			$name       = $order_item instanceof \WC_Order_Item ? (string) $order_item->get_name() : '';
			if ( '' === $name ) {
				/* translators: %d: WooCommerce order item ID. */
				$name = sprintf( __( 'Order item %d', 'dhyan-returns' ), $item->get_order_item_id() );
			}
			/* translators: 1: product name, 2: quantity. */
			$lines[]   = sprintf( __( '%1$s × %2$d', 'dhyan-returns' ), $name, $item->get_qty() );
			$quantity += $item->get_qty();

			$code             = $item->get_reason_code();
			$label            = '' === $code ? $no_reason : ( $reasons[ $code ] ?? $code );
			$labels[ $label ] = $label;
		}

		$amounts = self::amounts( $money );

		$row = array(
			$request->get_number(),
			$request->get_order_id(),
			null !== $order ? (string) $order->get_order_number() : '',
			self::date( $request->get_created_at() ),
			self::date( $request->get_updated_at() ),
			self::date( $request->get_closed_at() ),
			self::date( $request->get_due_by() ),
			Labels::status( $request->get_status() ),
			Texts::type( $request->get_type() ),
			Labels::resolution( $request->get_resolution() ),
			Texts::source( $request->get_source() ),
			implode( '; ', $lines ),
			$quantity,
			implode( '; ', array_values( $labels ) ),
			$amounts['refunded'],
			$request->get_currency(),
			$amounts['credit'],
			$amounts['credit_currency'],
		);
		if ( $with_email ) {
			$row[] = $request->get_customer_email();
		}

		return $row;
	}

	/**
	 * Refunded and store credit sums of a request's events ('' when none). Pure.
	 *
	 * @param RequestEvent[] $events Refund and credit events.
	 * @return array{refunded: string, credit: string, credit_currency: string}
	 */
	public static function amounts( array $events ): array {
		$refunded        = null;
		$credit          = null;
		$credit_currency = '';
		foreach ( $events as $event ) {
			$data   = $event->get_data();
			$amount = isset( $data['amount'] ) && is_scalar( $data['amount'] ) && is_numeric( (string) $data['amount'] ) ? (float) $data['amount'] : null;
			if ( null === $amount || $amount < 0 ) {
				continue;
			}
			if ( RequestEvent::TYPE_REFUND === $event->get_type() ) {
				$refunded = ( $refunded ?? 0.0 ) + $amount;
			} elseif ( RequestEvent::TYPE_CREDIT === $event->get_type() ) {
				$credit = ( $credit ?? 0.0 ) + $amount;
				if ( '' === $credit_currency && isset( $data['currency'] ) && is_string( $data['currency'] ) ) {
					$credit_currency = $data['currency'];
				}
			}
		}

		return array(
			'refunded'        => null === $refunded ? '' : number_format( $refunded, 2, '.', '' ),
			'credit'          => null === $credit ? '' : number_format( $credit, 2, '.', '' ),
			'credit_currency' => $credit_currency,
		);
	}

	/**
	 * The download's file name, in site time: `return-requests-2026-11-30-1530.csv`.
	 */
	public static function file_name(): string {
		return 'return-requests-' . wp_date( 'Y-m-d-Hi' ) . '.csv';
	}

	/**
	 * Orders by ID (one read for the batch).
	 *
	 * @param int[] $ids Order IDs.
	 * @return array<int, \WC_Order>
	 */
	private static function orders( array $ids ): array {
		if ( array() === $ids ) {
			return array();
		}

		$found  = wc_get_orders(
			array(
				'include' => $ids,
				'limit'   => count( $ids ),
				'type'    => 'shop_order',
				'status'  => array_keys( wc_get_order_statuses() ),
			)
		);
		$orders = array();
		foreach ( is_array( $found ) ? $found : array() as $order ) {
			$orders[ (int) $order->get_id() ] = $order;
		}

		return $orders;
	}

	/**
	 * Reason code => label from the settings.
	 *
	 * @return array<string, string>
	 */
	private static function reason_labels(): array {
		$labels = array();
		foreach ( ( new SettingsStore() )->get()->get_reasons() as $reason ) {
			$labels[ $reason['code'] ] = $reason['label'];
		}

		return $labels;
	}

	/**
	 * A date as UTC `Y-m-d H:i:s`, '' for none.
	 *
	 * @param \DateTimeImmutable|null $date Date.
	 */
	private static function date( ?\DateTimeImmutable $date ): string {
		return null === $date ? '' : $date->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}
}
