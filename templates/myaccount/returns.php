<?php
/**
 * My Account → Returns: the customer's return requests and the orders with
 * items that can still be returned.
 *
 * Override: yourtheme/woocommerce/dhyan-returns/myaccount/returns.php
 *
 * @package DhyanSoftware\Returns
 * @version 1.0.0
 *
 * @var array<int, array{number: string, date: string, order_number: string, status: string, url: string}> $requests Requests, newest first.
 * @var array<int, array{number: string, date: string, url: string}> $orders Orders with returnable items.
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;
?>
<section class="dhyan-returns-list" aria-labelledby="dhyan-returns-list-title">
	<h2 class="dhyan-returns-title" id="dhyan-returns-list-title"><?php esc_html_e( 'Your return requests', 'dhyan-returns' ); ?></h2>
	<?php if ( array() === $requests ) : ?>
		<p class="dhyan-returns-empty"><?php esc_html_e( 'You have no return requests yet.', 'dhyan-returns' ); ?></p>
	<?php else : ?>
		<table class="woocommerce-orders-table shop_table shop_table_responsive my_account_orders dhyan-returns-table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Request', 'dhyan-returns' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Date', 'dhyan-returns' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Order', 'dhyan-returns' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'dhyan-returns' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $requests as $dhyan_returns_request ) : ?>
					<tr>
						<th scope="row" data-title="<?php esc_attr_e( 'Request', 'dhyan-returns' ); ?>"><a href="<?php echo esc_url( $dhyan_returns_request['url'] ); ?>"><?php echo esc_html( $dhyan_returns_request['number'] ); ?></a></th>
						<td data-title="<?php esc_attr_e( 'Date', 'dhyan-returns' ); ?>"><?php echo esc_html( $dhyan_returns_request['date'] ); ?></td>
						<td data-title="<?php esc_attr_e( 'Order', 'dhyan-returns' ); ?>"><?php echo esc_html( '#' . $dhyan_returns_request['order_number'] ); ?></td>
						<td data-title="<?php esc_attr_e( 'Status', 'dhyan-returns' ); ?>"><span class="dhyan-returns-status"><?php echo esc_html( $dhyan_returns_request['status'] ); ?></span></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>

	<h2 class="dhyan-returns-title"><?php esc_html_e( 'Orders you can return', 'dhyan-returns' ); ?></h2>
	<?php if ( array() === $orders ) : ?>
		<p class="dhyan-returns-empty"><?php esc_html_e( 'None of your recent orders has items that can be returned.', 'dhyan-returns' ); ?></p>
	<?php else : ?>
		<ul class="dhyan-returns-orders">
			<?php foreach ( $orders as $dhyan_returns_order ) : ?>
				<li>
					<span class="dhyan-returns-orders__label">
						<?php
						/* translators: 1: order number, 2: order date. */
						echo esc_html( sprintf( __( 'Order #%1$s, %2$s', 'dhyan-returns' ), $dhyan_returns_order['number'], $dhyan_returns_order['date'] ) );
						?>
					</span>
					<a class="woocommerce-button button wp-element-button dhyan-returns-button" href="<?php echo esc_url( $dhyan_returns_order['url'] ); ?>">
						<?php esc_html_e( 'Return items', 'dhyan-returns' ); ?>
						<span class="screen-reader-text">
							<?php
							/* translators: %s: order number. */
							echo esc_html( sprintf( __( 'from order #%s', 'dhyan-returns' ), $dhyan_returns_order['number'] ) );
							?>
						</span>
					</a>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
</section>
