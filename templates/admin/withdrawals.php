<?php
/**
 * Admin: WooCommerce order withdrawal requests (WooCommerce → Returns → WooCommerce withdrawal requests).
 *
 * The plugin's own admin template; themes cannot override it. It only
 * escapes and prints the values WithdrawalsScreen::list_view() prepared.
 *
 * @package DhyanSoftware\Returns
 *
 * @var array<string, mixed> $view View values (see Admin\WithdrawalsScreen::list_view()).
 */

declare( strict_types=1 );

use DhyanSoftware\Returns\Admin\ReturnsPage;

defined( 'ABSPATH' ) || exit;

$dhyan_returns_rows = (array) $view['rows'];
?>
<div class="wrap dhyan-returns-admin dhyan-returns-admin--withdrawals">
	<h1 class="wp-heading-inline"><?php esc_html_e( 'WooCommerce withdrawal requests', 'dhyan-returns' ); ?></h1>
	<a href="<?php echo esc_url( (string) $view['returns_url'] ); ?>" class="page-title-action"><?php esc_html_e( 'All returns', 'dhyan-returns' ); ?></a>
	<hr class="wp-header-end">

	<?php if ( '' !== $view['notice'] ) : ?>
		<?php ReturnsPage::print_notice( (string) $view['notice'] ); ?>
	<?php endif; ?>

	<?php if ( ! $view['enabled'] ) : ?>
		<div class="notice notice-info inline" role="status">
			<p>
				<?php esc_html_e( 'WooCommerce\'s order withdrawal form is turned off, so customers cannot send new withdrawal requests through it. Orders where they used it before are still listed here.', 'dhyan-returns' ); ?>
				<a href="<?php echo esc_url( (string) $view['features_url'] ); ?>"><?php esc_html_e( 'Turn it on in WooCommerce → Settings → Advanced → Features', 'dhyan-returns' ); ?></a>
			</p>
		</div>
	<?php endif; ?>

	<p class="dhyan-returns-intro">
		<?php esc_html_e( 'These orders have a withdrawal request sent through WooCommerce\'s own order withdrawal form. WooCommerce emails you the customer\'s details, including any items they named. This list helps you record each one as a withdrawal request, so you can track it with your other returns.', 'dhyan-returns' ); ?>
	</p>

	<?php if ( array() === $dhyan_returns_rows ) : ?>
		<p><?php esc_html_e( 'No orders have a WooCommerce withdrawal request.', 'dhyan-returns' ); ?></p>
	<?php else : ?>
		<p class="dhyan-returns-muted">
			<?php
			/* translators: %s: number of orders. */
			echo esc_html( sprintf( _n( '%s order', '%s orders', (int) $view['total'], 'dhyan-returns' ), number_format_i18n( (int) $view['total'] ) ) );
			?>
		</p>
		<table class="widefat striped dhyan-returns-withdrawals">
			<caption class="screen-reader-text"><?php esc_html_e( 'Orders with a WooCommerce withdrawal request, newest first', 'dhyan-returns' ); ?></caption>
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Order', 'dhyan-returns' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Placed', 'dhyan-returns' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Order status', 'dhyan-returns' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Customer', 'dhyan-returns' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Withdrawal request', 'dhyan-returns' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $dhyan_returns_rows as $dhyan_returns_row ) : ?>
					<tr>
						<th scope="row">
							<a href="<?php echo esc_url( (string) $dhyan_returns_row['url'] ); ?>">
								<?php
								/* translators: %s: order number. */
								echo esc_html( sprintf( __( 'Order #%s', 'dhyan-returns' ), (string) $dhyan_returns_row['number'] ) );
								?>
							</a>
						</th>
						<td><time datetime="<?php echo esc_attr( (string) $dhyan_returns_row['datetime'] ); ?>"><?php echo esc_html( (string) $dhyan_returns_row['date'] ); ?></time></td>
						<td><?php echo esc_html( (string) $dhyan_returns_row['status'] ); ?></td>
						<td><?php echo esc_html( (string) $dhyan_returns_row['customer'] ); ?></td>
						<td>
							<?php if ( is_array( $dhyan_returns_row['request'] ) ) : ?>
								<?php esc_html_e( 'Recorded as', 'dhyan-returns' ); ?>
								<a href="<?php echo esc_url( (string) $dhyan_returns_row['request']['url'] ); ?>"><?php echo esc_html( (string) $dhyan_returns_row['request']['number'] ); ?></a>
								<span class="dhyan-returns-status dhyan-returns-status--<?php echo esc_attr( (string) $dhyan_returns_row['request']['status'] ); ?>"><?php echo esc_html( (string) $dhyan_returns_row['request']['status_text'] ); ?></span>
							<?php else : ?>
								<a class="button" href="<?php echo esc_url( (string) $dhyan_returns_row['record_url'] ); ?>">
									<?php esc_html_e( 'Record', 'dhyan-returns' ); ?>
									<span class="screen-reader-text">
										<?php
										/* translators: %s: order number. */
										echo esc_html( sprintf( __( 'the withdrawal request of order #%s', 'dhyan-returns' ), (string) $dhyan_returns_row['number'] ) );
										?>
									</span>
								</a>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php if ( (int) $view['pages'] > 1 ) : ?>
			<nav class="dhyan-returns-pagination" aria-label="<?php esc_attr_e( 'Pages of withdrawal requests', 'dhyan-returns' ); ?>">
				<?php
				echo wp_kses_post(
					(string) paginate_links(
						array(
							'base'    => (string) $view['page_url'],
							'format'  => '',
							'current' => (int) $view['page'],
							'total'   => (int) $view['pages'],
						)
					)
				);
				?>
			</nav>
		<?php endif; ?>
	<?php endif; ?>
</div>
