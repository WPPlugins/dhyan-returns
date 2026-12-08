<?php
/**
 * Admin: one return request (WooCommerce → Returns → request).
 *
 * The plugin's own admin template; it is not loaded through
 * wc_get_template(), so themes cannot override it. It only escapes and
 * prints the values RequestScreen prepared.
 *
 * @package DhyanSoftware\Returns
 *
 * @var array<string, mixed> $view View values (see Admin\RequestScreen::view()).
 */

declare( strict_types=1 );

use DhyanSoftware\Returns\Admin\ReturnsPage;
use DhyanSoftware\Returns\Admin\Texts;

defined( 'ABSPATH' ) || exit;

$dhyan_returns_request = is_array( $view['request'] ?? null ) ? $view['request'] : null;
?>
<div class="wrap dhyan-returns-admin dhyan-returns-admin--request">
	<?php if ( null === $dhyan_returns_request ) : ?>
		<h1><?php esc_html_e( 'Return request', 'dhyan-returns' ); ?></h1>
		<div class="notice notice-error" role="alert"><p><?php esc_html_e( 'That return request does not exist.', 'dhyan-returns' ); ?></p></div>
		<p><a href="<?php echo esc_url( (string) $view['list_url'] ); ?>"><?php esc_html_e( 'Back to all returns', 'dhyan-returns' ); ?></a></p>
	</div>
		<?php
		return;
	endif;

	$dhyan_returns_forms   = (array) $view['forms'];
	$dhyan_returns_summary = (array) $view['summary'];
	$dhyan_returns_order   = (array) $view['order'];
	$dhyan_returns_cust    = (array) $view['customer'];
	?>
	<h1 class="wp-heading-inline">
		<?php
		/* translators: %s: return request number. */
		echo esc_html( sprintf( __( 'Return request %s', 'dhyan-returns' ), (string) $dhyan_returns_request['number'] ) );
		?>
	</h1>
	<a href="<?php echo esc_url( (string) $view['list_url'] ); ?>" class="page-title-action"><?php esc_html_e( 'All returns', 'dhyan-returns' ); ?></a>
	<hr class="wp-header-end">

	<?php if ( array() !== $dhyan_returns_summary ) : ?>
		<div class="notice notice-error inline dhyan-returns-error-summary" role="alert" tabindex="-1" id="dhyan-returns-error-summary">
			<p><strong><?php esc_html_e( 'Nothing was changed. Please correct the following:', 'dhyan-returns' ); ?></strong></p>
			<ul>
				<?php foreach ( $dhyan_returns_summary as $dhyan_returns_error ) : ?>
					<li>
						<?php if ( '' !== $dhyan_returns_error['href'] ) : ?>
							<a href="<?php echo esc_attr( (string) $dhyan_returns_error['href'] ); ?>"><?php echo esc_html( (string) $dhyan_returns_error['text'] ); ?></a>
						<?php else : ?>
							<?php echo esc_html( (string) $dhyan_returns_error['text'] ); ?>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>
		</div>
	<?php elseif ( '' !== $view['notice'] ) : ?>
		<?php ReturnsPage::print_notice( (string) $view['notice'] ); ?>
	<?php endif; ?>

	<div class="dhyan-returns-layout">
		<div class="dhyan-returns-main">
			<h2><?php esc_html_e( 'Details', 'dhyan-returns' ); ?></h2>
			<table class="widefat striped dhyan-returns-details">
				<tbody>
					<tr>
						<th scope="row"><?php esc_html_e( 'Status', 'dhyan-returns' ); ?></th>
						<td><span class="dhyan-returns-status dhyan-returns-status--<?php echo esc_attr( (string) $dhyan_returns_request['status'] ); ?>"><?php echo esc_html( (string) $dhyan_returns_request['status_text'] ); ?></span></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Type', 'dhyan-returns' ); ?></th>
						<td><?php echo esc_html( (string) $dhyan_returns_request['type_text'] ); ?></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Outcome', 'dhyan-returns' ); ?></th>
						<td><?php echo esc_html( (string) $dhyan_returns_request['resolution'] ); ?></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Order', 'dhyan-returns' ); ?></th>
						<td>
							<?php if ( $dhyan_returns_order['exists'] ) : ?>
								<a href="<?php echo esc_url( (string) $dhyan_returns_order['url'] ); ?>">
									<?php
									/* translators: %s: order number. */
									echo esc_html( sprintf( __( 'Order #%s', 'dhyan-returns' ), (string) $dhyan_returns_order['number'] ) );
									?>
								</a>
							<?php else : ?>
								<?php esc_html_e( 'Order deleted', 'dhyan-returns' ); ?>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Customer', 'dhyan-returns' ); ?></th>
						<td>
							<?php if ( '' !== $dhyan_returns_cust['profile_url'] ) : ?>
								<a href="<?php echo esc_url( (string) $dhyan_returns_cust['profile_url'] ); ?>"><?php echo esc_html( (string) $dhyan_returns_cust['label'] ); ?></a>
							<?php else : ?>
								<?php echo esc_html( (string) $dhyan_returns_cust['label'] ); ?>
							<?php endif; ?>
							<?php if ( '' !== $dhyan_returns_cust['email'] ) : ?>
								<br><span class="dhyan-returns-muted"><?php esc_html_e( 'Billing email:', 'dhyan-returns' ); ?></span> <?php echo esc_html( (string) $dhyan_returns_cust['email'] ); ?>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Submitted from', 'dhyan-returns' ); ?></th>
						<td>
							<?php echo esc_html( (string) $dhyan_returns_request['source_text'] ); ?>
							<?php if ( '' !== $dhyan_returns_request['imported'] ) : ?>
								<br><span class="dhyan-returns-muted"><?php echo esc_html( (string) $dhyan_returns_request['imported'] ); ?></span>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Created', 'dhyan-returns' ); ?></th>
						<td><?php echo esc_html( (string) $dhyan_returns_request['created'] ); ?></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Last updated', 'dhyan-returns' ); ?></th>
						<td><?php echo esc_html( (string) $dhyan_returns_request['updated'] ); ?></td>
					</tr>
					<?php if ( '' !== $dhyan_returns_request['informed_on'] ) : ?>
						<tr>
							<th scope="row"><?php esc_html_e( 'You were informed on', 'dhyan-returns' ); ?></th>
							<td><?php echo esc_html( (string) $dhyan_returns_request['informed_on'] ); ?></td>
						</tr>
					<?php endif; ?>
					<?php if ( '' !== $dhyan_returns_request['reimburse_by'] ) : ?>
						<tr>
							<th scope="row"><?php esc_html_e( 'Reimburse by', 'dhyan-returns' ); ?></th>
							<td>
								<?php echo esc_html( (string) $dhyan_returns_request['reimburse_by'] ); ?>
								<br><span class="dhyan-returns-muted"><?php esc_html_e( '14 days after the date you were informed. Shown to help you plan; check the rules that apply to your store.', 'dhyan-returns' ); ?></span>
							</td>
						</tr>
					<?php endif; ?>
					<?php if ( '' !== $dhyan_returns_request['closed'] ) : ?>
						<tr>
							<th scope="row"><?php esc_html_e( 'Closed', 'dhyan-returns' ); ?></th>
							<td><?php echo esc_html( (string) $dhyan_returns_request['closed'] ); ?></td>
						</tr>
					<?php endif; ?>
				</tbody>
			</table>

			<h2><?php esc_html_e( 'Items', 'dhyan-returns' ); ?></h2>
			<table class="widefat striped dhyan-returns-items">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Product', 'dhyan-returns' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Quantity', 'dhyan-returns' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Reason', 'dhyan-returns' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( (array) $view['items'] as $dhyan_returns_item ) : ?>
						<tr>
							<td>
								<?php echo esc_html( (string) $dhyan_returns_item['name'] ); ?>
								<?php if ( '' !== $dhyan_returns_item['comment'] ) : ?>
									<p class="dhyan-returns-comment"><span class="dhyan-returns-muted"><?php esc_html_e( 'Customer comment:', 'dhyan-returns' ); ?></span> <?php echo esc_html( (string) $dhyan_returns_item['comment'] ); ?></p>
								<?php endif; ?>
							</td>
							<td><?php echo esc_html( (string) $dhyan_returns_item['qty'] ); ?></td>
							<td>
								<?php if ( Texts::NONE === $dhyan_returns_item['reason'] ) : ?>
									<span aria-hidden="true"><?php echo esc_html( Texts::NONE ); ?></span><span class="screen-reader-text"><?php esc_html_e( 'No reason given', 'dhyan-returns' ); ?></span>
								<?php else : ?>
									<?php echo esc_html( (string) $dhyan_returns_item['reason'] ); ?>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>

			<?php
			/**
			 * Fires on the merchant's request screen, after the items and before the history.
			 *
			 * The callback prints its own, escaped output.
			 *
			 * @since 1.1.0
			 *
			 * @param int $request_id Request ID.
			 */
			do_action( 'dhyan_returns_admin_request_details', (int) $dhyan_returns_request['id'] );
			?>

			<h2><?php esc_html_e( 'History', 'dhyan-returns' ); ?></h2>
			<ol class="dhyan-returns-history">
				<?php foreach ( (array) $view['history'] as $dhyan_returns_event ) : ?>
					<li class="dhyan-returns-history__entry">
						<p class="dhyan-returns-history__meta">
							<time datetime="<?php echo esc_attr( (string) $dhyan_returns_event['datetime'] ); ?>"><?php echo esc_html( (string) $dhyan_returns_event['date'] ); ?></time>
							— <?php echo esc_html( (string) $dhyan_returns_event['actor'] ); ?>
							— <span class="dhyan-returns-muted"><?php echo esc_html( (string) $dhyan_returns_event['visibility'] ); ?></span>
						</p>
						<p class="dhyan-returns-history__title"><?php echo esc_html( (string) $dhyan_returns_event['title'] ); ?></p>
						<?php if ( '' !== $dhyan_returns_event['body'] ) : ?>
							<blockquote class="dhyan-returns-history__body"><?php echo nl2br( esc_html( (string) $dhyan_returns_event['body'] ) ); ?></blockquote>
						<?php endif; ?>
						<?php if ( '' !== $dhyan_returns_event['link_url'] ) : ?>
							<p><a href="<?php echo esc_url( (string) $dhyan_returns_event['link_url'] ); ?>"><?php echo esc_html( (string) $dhyan_returns_event['link_text'] ); ?></a></p>
						<?php elseif ( '' !== $dhyan_returns_event['link_text'] ) : ?>
							<p><?php echo esc_html( (string) $dhyan_returns_event['link_text'] ); ?></p>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ol>
		</div>

		<div class="dhyan-returns-side">
			<h2><?php esc_html_e( 'Actions', 'dhyan-returns' ); ?></h2>
			<?php if ( array() === $dhyan_returns_forms ) : ?>
				<p><?php esc_html_e( 'This request is closed. No further actions are possible.', 'dhyan-returns' ); ?></p>
			<?php endif; ?>

			<?php
			foreach ( array( 'label', 'approve', 'reject', 'receive', 'complete', 'refund', 'credit', 'resolution' ) as $dhyan_returns_step ) {
				if ( isset( $dhyan_returns_forms[ $dhyan_returns_step ] ) && is_array( $dhyan_returns_forms[ $dhyan_returns_step ] ) ) {
					$dhyan_returns_form = $dhyan_returns_forms[ $dhyan_returns_step ];
					include __DIR__ . '/parts/form-' . $dhyan_returns_step . '.php';
				}
			}
			?>
		</div>
	</div>
</div>
