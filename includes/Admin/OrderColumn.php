<?php
/**
 * "Returns" column on WooCommerce → Orders.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Admin;

use DhyanSoftware\Returns\Access\Capability;
use DhyanSoftware\Returns\Persistence\RequestRepository;

defined( 'ABSPATH' ) || exit;

/**
 * A "Returns" column on the orders list of both storages: the number of
 * requests of each order and how many are open ("2 (1 open)"), linked to
 * the Returns list filtered by that order, or "—".
 *
 * Cost: ONE grouped query on the plugin's table per list page, none per
 * row. The order IDs of the page are collected before the first row:
 * - HPOS (`admin.php?page=wc-orders`): WooCommerce's list table applies
 *   `woocommerce_order_list_table_prepare_items_query_args` right before
 *   its `wc_get_orders()` call; that filter arms a one-shot
 *   `woocommerce_order_query` filter, which reads the IDs from the results
 *   of exactly that query and removes itself.
 * - Posts storage (`edit.php?post_type=shop_order`): the page's main
 *   `WP_Query` holds the rows; its posts are read on the first cell.
 * The counts of all those orders are then read with one
 * `GROUP BY order_id, status` and kept for the request. An order that was
 * not collected (another plugin printing the list table differently) is
 * read on its own, so the column is never wrong.
 *
 * The hooks are added only on the orders list screen and only for users
 * with the returns capability. The column can be hidden in Screen Options
 * (WordPress's own column toggles).
 */
final class OrderColumn {

	public const COLUMN = 'dhyan_returns';

	/**
	 * Order IDs of the page, collected before the first row (null = not yet).
	 *
	 * @var int[]|null
	 */
	private static ?array $page_ids = null;

	/**
	 * Counts per order (total and open) read in this request.
	 *
	 * @var array<int, array{total: int, open: int}>
	 */
	private static array $counts = array();

	/**
	 * Whether the one-shot order query capture is armed.
	 *
	 * @var bool
	 */
	private static bool $armed = false;

	/**
	 * Page and page size of the armed list query (the capture takes only that query's results).
	 *
	 * @var array{limit: int, page: int}
	 */
	private static array $armed_page = array(
		'limit' => 0,
		'page'  => 0,
	);

	/**
	 * Hook the screen check (admin requests only).
	 */
	public static function init(): void {
		add_action( 'current_screen', array( self::class, 'setup' ) );
	}

	/**
	 * On the orders list screen of the active storage, add the column hooks.
	 *
	 * @param mixed $screen Current screen.
	 */
	public static function setup( $screen ): void {
		if ( ! $screen instanceof \WP_Screen || ! Capability::current_user_can_manage() ) {
			return;
		}

		$order_screen = OrderPanel::screen_id();
		if ( '' === $order_screen ) {
			return;
		}

		if ( 'shop_order' === $order_screen ) {
			if ( 'edit-shop_order' !== $screen->id ) {
				return;
			}
			add_filter( 'manage_edit-shop_order_columns', array( self::class, 'columns' ), 20 );
			add_action( 'manage_shop_order_posts_custom_column', array( self::class, 'render_legacy' ), 10, 2 );
			return;
		}

		if ( $order_screen !== $screen->id || in_array( ReturnsPage::get_string( 'action' ), array( 'edit', 'new' ), true ) ) {
			return;
		}
		add_filter( 'manage_' . $order_screen . '_columns', array( self::class, 'columns' ), 20 );
		add_action( 'manage_' . $order_screen . '_custom_column', array( self::class, 'render_hpos' ), 10, 2 );
		add_filter( 'woocommerce_order_list_table_prepare_items_query_args', array( self::class, 'arm' ), PHP_INT_MAX );
	}

	/**
	 * Add the column before the actions column (or at the end).
	 *
	 * @param mixed $columns Column ID => title.
	 * @return mixed
	 */
	public static function columns( $columns ) {
		if ( ! is_array( $columns ) ) {
			return $columns;
		}

		$title  = __( 'Returns', 'dhyan-returns' );
		$result = array();
		$added  = false;
		foreach ( $columns as $id => $label ) {
			if ( ! $added && 'wc_actions' === $id ) {
				$result[ self::COLUMN ] = $title;
				$added                  = true;
			}
			$result[ $id ] = $label;
		}
		if ( ! $added ) {
			$result[ self::COLUMN ] = $title;
		}

		return $result;
	}

	/**
	 * HPOS: arm the capture of the next order query's results (a pass-through filter).
	 *
	 * @param mixed $args Query arguments of the orders list.
	 * @return mixed
	 */
	public static function arm( $args ) {
		if ( ! is_array( $args ) ) {
			return $args;
		}

		self::$armed_page = array(
			'limit' => (int) ( $args['limit'] ?? 0 ),
			'page'  => max( 1, (int) ( $args['page'] ?? 1 ) ),
		);
		if ( ! self::$armed ) {
			self::$armed = true;
			add_filter( 'woocommerce_order_query', array( self::class, 'capture' ), PHP_INT_MAX, 2 );
		}

		return $args;
	}

	/**
	 * HPOS: read the order IDs from the list's query results, then disarm (a
	 * pass-through filter). Only the paginated query with the armed page and
	 * page size counts: WooCommerce may run other order queries while it
	 * loads the page's orders (refunds, for example), and those are ignored.
	 *
	 * @param mixed $results Results of wc_get_orders().
	 * @param mixed $args    Query arguments.
	 * @return mixed
	 */
	public static function capture( $results, $args = array() ) {
		if ( ! is_object( $results ) || ! isset( $results->orders ) || ! is_array( $args ) || empty( $args['paginate'] )
			|| (int) ( $args['limit'] ?? 0 ) !== self::$armed_page['limit']
			|| max( 1, (int) ( $args['page'] ?? 1 ) ) !== self::$armed_page['page'] ) {
			return $results;
		}

		remove_filter( 'woocommerce_order_query', array( self::class, 'capture' ), PHP_INT_MAX );
		self::$armed = false;

		$ids = array();
		foreach ( is_array( $results->orders ) ? $results->orders : array() as $order ) {
			$id = $order instanceof \WC_Abstract_Order ? $order->get_id() : ( is_int( $order ) ? $order : 0 );
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}
		self::$page_ids = $ids;

		return $results;
	}

	/**
	 * HPOS cell (`manage_woocommerce_page_wc-orders_custom_column`: column, WC_Order).
	 *
	 * @param mixed $column Column ID.
	 * @param mixed $order  Order.
	 */
	public static function render_hpos( $column, $order ): void {
		if ( self::COLUMN !== $column || ! $order instanceof \WC_Abstract_Order ) {
			return;
		}

		self::print_cell( $order->get_id() );
	}

	/**
	 * Posts storage cell (`manage_shop_order_posts_custom_column`: column, post ID).
	 *
	 * @param mixed $column  Column ID.
	 * @param mixed $post_id Post ID.
	 */
	public static function render_legacy( $column, $post_id ): void {
		if ( self::COLUMN !== $column ) {
			return;
		}

		if ( null === self::$page_ids ) {
			$ids   = array();
			$query = $GLOBALS['wp_query'] ?? null;
			foreach ( $query instanceof \WP_Query ? $query->posts : array() as $post ) {
				$id = $post instanceof \WP_Post ? (int) $post->ID : (int) $post;
				if ( $id > 0 ) {
					$ids[] = $id;
				}
			}
			self::$page_ids = $ids;
		}

		self::print_cell( (int) $post_id );
	}

	/**
	 * Print one cell.
	 *
	 * @param int $order_id Order ID.
	 */
	private static function print_cell( int $order_id ): void {
		if ( $order_id < 1 || ! Capability::current_user_can_manage() ) {
			return;
		}

		$counts = self::counts_for( $order_id );
		$label  = Counts::order_label(
			$counts['total'],
			$counts['open'],
			/* translators: 1: number of return requests of the order, 2: how many of them are open. */
			__( '%1$d (%2$d open)', 'dhyan-returns' )
		);

		if ( $counts['total'] < 1 ) {
			printf(
				'<span aria-hidden="true">%1$s</span><span class="screen-reader-text">%2$s</span>',
				esc_html( $label ),
				esc_html__( 'No return requests', 'dhyan-returns' )
			);
			return;
		}

		printf(
			'<a href="%1$s" aria-label="%2$s">%3$s</a>',
			esc_url( ReturnsPage::url( array( 's' => (string) $order_id ) ) ),
			esc_attr(
				sprintf(
					/* translators: 1: number of return requests, 2: number of open ones. */
					_n( '%1$d return request, %2$d open: view in Returns', '%1$d return requests, %2$d open: view in Returns', $counts['total'], 'dhyan-returns' ),
					$counts['total'],
					$counts['open']
				)
			),
			esc_html( $label )
		);
	}

	/**
	 * Counts of one order: primed for the whole page on the first call.
	 *
	 * @param int                    $order_id Order ID.
	 * @param RequestRepository|null $requests Request storage (for tests).
	 * @return array{total: int, open: int}
	 */
	public static function counts_for( int $order_id, ?RequestRepository $requests = null ): array {
		if ( ! isset( self::$counts[ $order_id ] ) ) {
			$ids = array_values( array_diff( array_unique( self::$page_ids ?? array() ), array_keys( self::$counts ) ) );
			$ids = array_slice( $ids, 0, RequestRepository::MAX_ORDER_IDS );
			if ( ! in_array( $order_id, $ids, true ) ) {
				$ids = array( $order_id );
			}

			$rows = ( $requests ?? new RequestRepository() )->count_by_order_and_status( $ids );
			foreach ( Counts::per_order( $rows, $ids ) as $id => $tally ) {
				self::$counts[ $id ] = $tally;
			}
		}

		return self::$counts[ $order_id ] ?? array(
			'total' => 0,
			'open'  => 0,
		);
	}

	/**
	 * Forget the collected IDs and counts (tests; a second list in one request).
	 */
	public static function reset(): void {
		self::$page_ids = null;
		self::$counts   = array();
		if ( self::$armed ) {
			remove_filter( 'woocommerce_order_query', array( self::class, 'capture' ), PHP_INT_MAX );
			self::$armed = false;
		}
	}

	/**
	 * Set the page's order IDs directly (tests).
	 *
	 * @param int[]|null $ids Order IDs.
	 */
	public static function set_page_ids( ?array $ids ): void {
		self::$page_ids = $ids;
	}
}
