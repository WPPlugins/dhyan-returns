<?php
/**
 * "Return requests" panel on the WooCommerce order screen.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Admin;

use DhyanSoftware\Returns\Access\Capability;
use DhyanSoftware\Returns\Domain\ReturnRequest;
use DhyanSoftware\Returns\Integrations\CoreWithdrawal;
use DhyanSoftware\Returns\Persistence\RequestRepository;
use DhyanSoftware\Returns\Portal\Labels;

defined( 'ABSPATH' ) || exit;

/**
 * A read-only meta box on the order edit screen, for both order storages:
 * `add_meta_box()` on `wc_get_page_screen_id( 'shop-order' )`
 * (`woocommerce_page_wc-orders` with HPOS, `shop_order` with posts storage).
 * The callback receives a WC_Order (HPOS) or a WP_Post (posts storage);
 * both are resolved with `wc_get_order()`.
 *
 * Lists that order's requests, newest first (at most LIMIT, then a link to
 * the Returns list filtered by the order): number linked to the request
 * screen, status, type, outcome, date. No customer data. Nothing here
 * changes a request or an order, so there is no form and no nonce.
 *
 * Queries on the plugin's tables: two (the rows with their count) and only
 * on the order edit screen.
 */
final class OrderPanel {

	public const BOX_ID = 'dhyan-returns-order-requests';

	/** Requests shown in the panel before "view all". */
	public const LIMIT = 10;

	/**
	 * Hook the meta box and the stylesheet (admin requests only).
	 */
	public static function init(): void {
		add_action( 'add_meta_boxes', array( self::class, 'register' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * The order edit screen ID of the active storage ('' without WooCommerce).
	 */
	public static function screen_id(): string {
		return function_exists( 'wc_get_page_screen_id' ) ? (string) wc_get_page_screen_id( 'shop-order' ) : '';
	}

	/**
	 * Add the meta box on the order screen (`add_meta_boxes`: the screen ID
	 * or post type, then the order or the post).
	 *
	 * @param mixed $screen_id Screen ID (HPOS) or post type (posts storage).
	 * @param mixed $item      WC_Order (HPOS) or WP_Post (posts storage).
	 */
	public static function register( $screen_id, $item = null ): void {
		$screen = self::screen_id();
		if ( '' === $screen || $screen !== $screen_id || ! Capability::current_user_can_manage() ) {
			return;
		}

		if ( null === self::order( $item ) ) {
			return;
		}

		add_meta_box(
			self::BOX_ID,
			__( 'Return requests', 'dhyan-returns' ),
			array( self::class, 'render' ),
			$screen,
			'normal',
			'default'
		);
	}

	/**
	 * The saved order behind a meta box argument, or null (a refund, a new
	 * order that was never saved, anything else).
	 *
	 * @param mixed $item WC_Order, WP_Post or an order ID.
	 */
	public static function order( $item ): ?\WC_Order {
		if ( $item instanceof \WP_Post ) {
			$item = $item->ID;
		}
		if ( ! $item instanceof \WC_Order && ! is_int( $item ) ) {
			return null;
		}

		$order = wc_get_order( $item );
		if ( ! $order instanceof \WC_Order || $order->get_id() < 1 || 'auto-draft' === $order->get_status() ) {
			return null;
		}

		return $order;
	}

	/**
	 * Print the panel (the meta box callback). The capability is checked
	 * again: a filter may have changed who sees the order screen.
	 *
	 * @param mixed $item WC_Order (HPOS) or WP_Post (posts storage).
	 */
	public static function render( $item ): void {
		if ( ! Capability::current_user_can_manage() ) {
			return;
		}

		$order = self::order( $item );
		if ( null === $order ) {
			return;
		}

		$view       = self::view( $order->get_id() );
		$withdrawal = self::withdrawal_url( $order );
		?>
		<div class="dhyan-returns-admin dhyan-returns-order-panel">
			<?php if ( '' !== $withdrawal ) : ?>
				<p class="dhyan-returns-order-panel__withdrawal">
					<?php esc_html_e( 'The customer sent a withdrawal request for this order through WooCommerce\'s order withdrawal form.', 'dhyan-returns' ); ?>
					<a href="<?php echo esc_url( $withdrawal ); ?>"><?php esc_html_e( 'Record it as a withdrawal request', 'dhyan-returns' ); ?></a>
				</p>
			<?php endif; ?>
			<?php if ( array() === $view['rows'] ) : ?>
				<p><?php esc_html_e( 'No return requests for this order.', 'dhyan-returns' ); ?></p>
			<?php else : ?>
				<table class="widefat striped dhyan-returns-order-panel__table">
					<caption class="screen-reader-text"><?php esc_html_e( 'Return requests for this order, newest first', 'dhyan-returns' ); ?></caption>
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Request', 'dhyan-returns' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Status', 'dhyan-returns' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Type', 'dhyan-returns' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Outcome', 'dhyan-returns' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Date', 'dhyan-returns' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $view['rows'] as $row ) : ?>
							<tr>
								<th scope="row"><a href="<?php echo esc_url( $row['url'] ); ?>"><?php echo esc_html( $row['number'] ); ?></a></th>
								<td><span class="dhyan-returns-status dhyan-returns-status--<?php echo esc_attr( $row['status'] ); ?>"><?php echo esc_html( $row['status_label'] ); ?></span></td>
								<td><?php echo esc_html( $row['type'] ); ?></td>
								<td><?php echo esc_html( $row['outcome'] ); ?></td>
								<td><time datetime="<?php echo esc_attr( $row['datetime'] ); ?>"><?php echo esc_html( $row['date'] ); ?></time></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<?php if ( $view['more'] > 0 ) : ?>
					<p class="dhyan-returns-order-panel__more">
						<?php
						printf(
							/* translators: %s: number of further return requests. */
							esc_html( _n( 'and %s more', 'and %s more', $view['more'], 'dhyan-returns' ) ),
							esc_html( number_format_i18n( $view['more'] ) )
						);
						?>
						&mdash;
						<a href="<?php echo esc_url( $view['all_url'] ); ?>"><?php esc_html_e( 'view all return requests for this order', 'dhyan-returns' ); ?></a>
					</p>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * The panel's values for an order (no customer data).
	 *
	 * @param int                    $order_id Order ID.
	 * @param RequestRepository|null $requests Request storage (for tests).
	 * @return array{rows: array<int, array{number: string, url: string, status: string, status_label: string, type: string, outcome: string, datetime: string, date: string}>, total: int, more: int, all_url: string}
	 */
	public static function view( int $order_id, ?RequestRepository $requests = null ): array {
		$result = ( $requests ?? new RequestRepository() )->list(
			array(
				'order_id' => max( 1, $order_id ),
				'per_page' => self::LIMIT,
			)
		);

		$rows = array();
		foreach ( $result['items'] as $request ) {
			if ( $request->get_order_id() !== $order_id ) {
				continue;
			}
			$rows[] = self::row( $request );
		}

		return array(
			'rows'    => $rows,
			'total'   => $result['total'],
			'more'    => max( 0, $result['total'] - count( $rows ) ),
			'all_url' => ReturnsPage::url( array( 's' => (string) $order_id ) ),
		);
	}

	/**
	 * The link to record the order's WooCommerce withdrawal request (M10), or
	 * '' when WooCommerce did not mark the order or it is recorded already.
	 * Reads the plugin's table only for marked orders (one query).
	 *
	 * @param \WC_Order              $order    Order.
	 * @param RequestRepository|null $requests Request storage (for tests).
	 * @param CoreWithdrawal|null    $core     WooCommerce's withdrawal feature (for tests).
	 */
	public static function withdrawal_url( \WC_Order $order, ?RequestRepository $requests = null, ?CoreWithdrawal $core = null ): string {
		if ( ! ( $core ?? new CoreWithdrawal() )->is_requested( $order ) ) {
			return '';
		}

		$recorded = ( $requests ?? new RequestRepository() )->find_withdrawals_by_order_ids( array( (int) $order->get_id() ) );

		return array() === $recorded ? WithdrawalsScreen::form_url( (int) $order->get_id() ) : '';
	}

	/**
	 * One row of the panel.
	 *
	 * @param ReturnRequest $request Request.
	 * @return array{number: string, url: string, status: string, status_label: string, type: string, outcome: string, datetime: string, date: string}
	 */
	private static function row( ReturnRequest $request ): array {
		$created = $request->get_created_at();

		return array(
			'number'       => $request->get_number(),
			'url'          => ReturnsPage::url( array( 'request' => (string) $request->get_id() ) ),
			'status'       => $request->get_status(),
			'status_label' => Labels::status( $request->get_status() ),
			'type'         => Texts::type( $request->get_type() ),
			'outcome'      => Labels::resolution( $request->get_resolution() ),
			'datetime'     => $created->format( DATE_ATOM ),
			'date'         => Texts::date_time( $created ),
		);
	}

	/**
	 * Enqueue the admin stylesheet on the order edit screen only.
	 *
	 * @param mixed $hook_suffix Current admin page hook suffix.
	 */
	public static function enqueue( $hook_suffix ): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen instanceof \WP_Screen || ! Capability::current_user_can_manage() ) {
			return;
		}

		if ( ! self::is_edit_screen( is_string( $hook_suffix ) ? $hook_suffix : '', (string) $screen->id, self::screen_id(), ReturnsPage::get_string( 'action' ) ) ) {
			return;
		}

		wp_enqueue_style( ReturnsPage::STYLE_HANDLE, DHYAN_RETURNS_URL . 'assets/css/admin.css', array(), DHYAN_RETURNS_VERSION );
	}

	/**
	 * Whether a page is the order edit screen: with HPOS the orders page
	 * (`woocommerce_page_wc-orders`) with `action=edit`, which shares its
	 * screen ID with the orders list; with posts storage `post.php` on the
	 * `shop_order` screen. New orders (no panel) and the lists are not.
	 *
	 * @param string $hook_suffix     Hook suffix of the admin page.
	 * @param string $screen_id       Current screen ID.
	 * @param string $order_screen_id wc_get_page_screen_id( 'shop-order' ).
	 * @param string $action          The `action` query value.
	 */
	public static function is_edit_screen( string $hook_suffix, string $screen_id, string $order_screen_id, string $action ): bool {
		if ( '' === $order_screen_id || $screen_id !== $order_screen_id ) {
			return false;
		}

		if ( 'shop_order' === $order_screen_id ) {
			return 'post.php' === $hook_suffix;
		}

		return $hook_suffix === $order_screen_id && 'edit' === $action;
	}
}
