<?php
/**
 * Admin: record one WooCommerce order withdrawal request as a withdrawal request.
 *
 * The plugin's own admin template; themes cannot override it. It only
 * escapes and prints the values WithdrawalsScreen::form_view() prepared.
 *
 * @package DhyanSoftware\Returns
 *
 * @var array<string, mixed> $view View values (see Admin\WithdrawalsScreen::form_view()).
 */

declare( strict_types=1 );

use DhyanSoftware\Returns\Admin\ReturnsPage;

defined( 'ABSPATH' ) || exit;

$dhyan_returns_order   = is_array( $view['order'] ?? null ) ? $view['order'] : null;
$dhyan_returns_form    = is_array( $view['form'] ?? null ) ? $view['form'] : null;
$dhyan_returns_request = is_array( $view['request'] ?? null ) ? $view['request'] : null;
$dhyan_returns_summary = (array) $view['summary'];
?>
<div class="wrap dhyan-returns-admin dhyan-returns-admin--withdrawal">
	<h1 class="wp-heading-inline">
		<?php
		if ( null !== $dhyan_returns_order ) {
			/* translators: %s: order number. */
			echo esc_html( sprintf( __( 'Record the withdrawal request of order #%s', 'dhyan-returns' ), (string) $dhyan_returns_order['number'] ) );
		} else {
			esc_html_e( 'Record a withdrawal request', 'dhyan-returns' );
		}
		?>
	</h1>
	<a href="<?php echo esc_url( (string) $view['list_url'] ); ?>" class="page-title-action"><?php esc_html_e( 'All WooCommerce withdrawal requests', 'dhyan-returns' ); ?></a>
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

	<?php if ( null === $dhyan_returns_order || ( $view['missing'] && null === $dhyan_returns_request ) ) : ?>
		<div class="notice notice-error inline" role="alert"><p><?php esc_html_e( 'This order has no WooCommerce order withdrawal request.', 'dhyan-returns' ); ?></p></div>
		<p><a href="<?php echo esc_url( (string) $view['list_url'] ); ?>"><?php esc_html_e( 'Back to the WooCommerce withdrawal requests', 'dhyan-returns' ); ?></a></p>
	</div>
		<?php
		return;
	endif;
	?>

	<table class="widefat striped dhyan-returns-details">
		<tbody>
			<tr>
				<th scope="row"><?php esc_html_e( 'Order', 'dhyan-returns' ); ?></th>
				<td>
					<a href="<?php echo esc_url( (string) $dhyan_returns_order['url'] ); ?>">
						<?php
						/* translators: %s: order number. */
						echo esc_html( sprintf( __( 'Order #%s', 'dhyan-returns' ), (string) $dhyan_returns_order['number'] ) );
						?>
					</a>
					<span class="dhyan-returns-muted">(<?php echo esc_html( (string) $dhyan_returns_order['status'] ); ?>)</span>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Placed', 'dhyan-returns' ); ?></th>
				<td><time datetime="<?php echo esc_attr( (string) $dhyan_returns_order['datetime'] ); ?>"><?php echo esc_html( (string) $dhyan_returns_order['date'] ); ?></time></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Customer', 'dhyan-returns' ); ?></th>
				<td>
					<?php echo esc_html( (string) $dhyan_returns_order['customer'] ); ?>
					<?php if ( '' !== $dhyan_returns_order['email'] ) : ?>
						<br><span class="dhyan-returns-muted"><?php esc_html_e( 'Billing email:', 'dhyan-returns' ); ?></span> <?php echo esc_html( (string) $dhyan_returns_order['email'] ); ?>
					<?php endif; ?>
				</td>
			</tr>
		</tbody>
	</table>

	<?php if ( null !== $dhyan_returns_request ) : ?>
		<p class="dhyan-returns-recorded">
			<?php esc_html_e( 'This withdrawal request is recorded as', 'dhyan-returns' ); ?>
			<a href="<?php echo esc_url( (string) $dhyan_returns_request['url'] ); ?>"><?php echo esc_html( (string) $dhyan_returns_request['number'] ); ?></a>
			<span class="dhyan-returns-status dhyan-returns-status--<?php echo esc_attr( (string) $dhyan_returns_request['status'] ); ?>"><?php echo esc_html( (string) $dhyan_returns_request['status_text'] ); ?></span>
		</p>
	</div>
		<?php
		return;
	endif;

	if ( null === $dhyan_returns_form ) :
		?>
	</div>
		<?php
		return;
	endif;

	$dhyan_returns_informed_desc = 'dhyan-returns-withdrawal-informed-help' . ( '' !== $dhyan_returns_form['informed_error'] ? ' dhyan-returns-withdrawal-informed-error' : '' );
	?>
	<p class="dhyan-returns-intro">
		<?php esc_html_e( 'WooCommerce does not store which items the customer named: they are in the withdrawal email WooCommerce sent you. Choose those items below. Recording the request refunds nothing and sends no email; you approve, refund or settle it afterwards like any other request.', 'dhyan-returns' ); ?>
	</p>

	<form class="dhyan-returns-action dhyan-returns-withdrawal-form" method="post" action="<?php echo esc_url( (string) $dhyan_returns_form['action_url'] ); ?>">
		<input type="hidden" name="action" value="<?php echo esc_attr( (string) $dhyan_returns_form['action'] ); ?>">
		<input type="hidden" name="order_id" value="<?php echo esc_attr( (string) $dhyan_returns_form['order_id'] ); ?>">
		<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( (string) $dhyan_returns_form['nonce_action'] ) ); ?>">

		<h2><?php esc_html_e( 'Items', 'dhyan-returns' ); ?></h2>
		<?php if ( ! $dhyan_returns_form['has_lines'] ) : ?>
			<p><?php esc_html_e( 'Nothing is left to return in this order (every item is refunded or already in another request).', 'dhyan-returns' ); ?></p>
		<?php endif; ?>
		<table class="widefat striped dhyan-returns-withdrawal-items">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Product', 'dhyan-returns' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Ordered', 'dhyan-returns' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Quantity withdrawn', 'dhyan-returns' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( (array) $dhyan_returns_form['lines'] as $dhyan_returns_line ) : ?>
					<?php
					$dhyan_returns_id   = 'dhyan-returns-withdrawal-qty-' . (int) $dhyan_returns_line['item_id'];
					$dhyan_returns_desc = $dhyan_returns_id . '-help' . ( '' !== $dhyan_returns_line['error'] ? ' ' . $dhyan_returns_id . '-error' : '' );
					?>
					<tr class="<?php echo '' !== $dhyan_returns_line['error'] ? 'dhyan-returns-field--error' : ''; ?>">
						<th scope="row"><label for="<?php echo esc_attr( $dhyan_returns_id ); ?>"><?php echo esc_html( (string) $dhyan_returns_line['name'] ); ?></label></th>
						<td><?php echo esc_html( number_format_i18n( (int) $dhyan_returns_line['ordered'] ) ); ?></td>
						<td>
							<input type="number" class="small-text" id="<?php echo esc_attr( $dhyan_returns_id ); ?>" name="qty[<?php echo esc_attr( (string) $dhyan_returns_line['item_id'] ); ?>]" value="<?php echo esc_attr( (string) $dhyan_returns_line['value'] ); ?>" min="0" max="<?php echo esc_attr( (string) $dhyan_returns_line['max'] ); ?>" step="1" inputmode="numeric" aria-describedby="<?php echo esc_attr( $dhyan_returns_desc ); ?>"<?php echo '' !== $dhyan_returns_line['error'] ? ' aria-invalid="true"' : ''; ?><?php echo 0 === (int) $dhyan_returns_line['max'] ? ' disabled' : ''; ?>>
							<span class="description" id="<?php echo esc_attr( $dhyan_returns_id ); ?>-help">
								<?php
								/* translators: %s: quantity. */
								echo esc_html( sprintf( __( 'Up to %s', 'dhyan-returns' ), number_format_i18n( (int) $dhyan_returns_line['max'] ) ) );
								?>
							</span>
							<?php if ( '' !== $dhyan_returns_line['error'] ) : ?>
								<span class="dhyan-returns-field-error" id="<?php echo esc_attr( $dhyan_returns_id ); ?>-error"><?php echo esc_html( (string) $dhyan_returns_line['error'] ); ?></span>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>

		<p class="<?php echo '' !== $dhyan_returns_form['informed_error'] ? 'dhyan-returns-field--error' : ''; ?>">
			<label for="dhyan-returns-withdrawal-informed">
				<?php esc_html_e( 'Date you were informed', 'dhyan-returns' ); ?>
				<span class="dhyan-returns-required" aria-hidden="true">*</span>
			</label>
			<input type="date" id="dhyan-returns-withdrawal-informed" name="informed_on" value="<?php echo esc_attr( (string) $dhyan_returns_form['informed'] ); ?>" min="<?php echo esc_attr( (string) $dhyan_returns_form['informed_min'] ); ?>" max="<?php echo esc_attr( (string) $dhyan_returns_form['informed_max'] ); ?>" required aria-required="true" aria-describedby="<?php echo esc_attr( $dhyan_returns_informed_desc ); ?>"<?php echo '' !== $dhyan_returns_form['informed_error'] ? ' aria-invalid="true"' : ''; ?>>
			<span class="description" id="dhyan-returns-withdrawal-informed-help"><?php esc_html_e( 'Usually the day WooCommerce emailed you the withdrawal request (see the order notes). The request shows a "reimburse by" date 14 days later to help you plan.', 'dhyan-returns' ); ?></span>
			<?php if ( '' !== $dhyan_returns_form['informed_error'] ) : ?>
				<span class="dhyan-returns-field-error" id="dhyan-returns-withdrawal-informed-error"><?php echo esc_html( (string) $dhyan_returns_form['informed_error'] ); ?></span>
			<?php endif; ?>
		</p>

		<p class="<?php echo '' !== $dhyan_returns_form['resolution_error'] ? 'dhyan-returns-field--error' : ''; ?>">
			<label for="dhyan-returns-withdrawal-resolution"><?php esc_html_e( 'Outcome', 'dhyan-returns' ); ?></label>
			<select id="dhyan-returns-withdrawal-resolution" name="resolution" aria-describedby="dhyan-returns-withdrawal-resolution-help"<?php echo '' !== $dhyan_returns_form['resolution_error'] ? ' aria-invalid="true"' : ''; ?>>
				<?php foreach ( (array) $dhyan_returns_form['resolutions'] as $dhyan_returns_value => $dhyan_returns_label ) : ?>
					<option value="<?php echo esc_attr( (string) $dhyan_returns_value ); ?>"<?php selected( (string) $dhyan_returns_form['resolution'], (string) $dhyan_returns_value ); ?>><?php echo esc_html( (string) $dhyan_returns_label ); ?></option>
				<?php endforeach; ?>
			</select>
			<span class="description" id="dhyan-returns-withdrawal-resolution-help"><?php esc_html_e( 'Choose an exchange or store credit only when the customer asked for it. You can change the outcome later.', 'dhyan-returns' ); ?></span>
			<?php if ( '' !== $dhyan_returns_form['resolution_error'] ) : ?>
				<span class="dhyan-returns-field-error"><?php echo esc_html( (string) $dhyan_returns_form['resolution_error'] ); ?></span>
			<?php endif; ?>
		</p>

		<p><button type="submit" class="button button-primary"<?php echo $dhyan_returns_form['has_lines'] ? '' : ' disabled'; ?>><?php esc_html_e( 'Record withdrawal request', 'dhyan-returns' ); ?></button></p>
	</form>
</div>
