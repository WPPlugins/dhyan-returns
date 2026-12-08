<?php
/**
 * Admin action form: issue store credit (a WooCommerce coupon).
 *
 * The coupon code is never shown or printed here; it is emailed to the
 * customer and visible to the merchant on WooCommerce's coupon screen.
 *
 * @package DhyanSoftware\Returns
 *
 * @var array<string, mixed> $dhyan_returns_form Form values (see Admin\RequestScreen).
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;
?>
<form class="dhyan-returns-action dhyan-returns-action--money" method="post" action="<?php echo esc_url( (string) $dhyan_returns_form['action_url'] ); ?>">
	<h3><?php esc_html_e( 'Store credit', 'dhyan-returns' ); ?></h3>
	<?php if ( ! empty( $dhyan_returns_form['unavailable'] ) ) : ?>
		<p><?php esc_html_e( 'The order of this request no longer exists, so no store credit can be issued here.', 'dhyan-returns' ); ?></p>
	<?php else : ?>
		<?php $dhyan_returns_error = (string) $dhyan_returns_form['error']; ?>
		<input type="hidden" name="action" value="<?php echo esc_attr( (string) $dhyan_returns_form['action'] ); ?>">
		<input type="hidden" name="request_id" value="<?php echo esc_attr( (string) $dhyan_returns_form['request_id'] ); ?>">
		<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( (string) $dhyan_returns_form['nonce_action'] ) ); ?>">
		<?php if ( empty( $dhyan_returns_form['has_email'] ) ) : ?>
			<p class="dhyan-returns-muted"><?php esc_html_e( 'The order has no billing email. Add one to the order first: the coupon is restricted to it.', 'dhyan-returns' ); ?></p>
		<?php endif; ?>
		<p class="<?php echo '' !== $dhyan_returns_error ? 'dhyan-returns-field--error' : ''; ?>">
			<label for="dhyan-returns-credit-amount">
				<?php
				/* translators: %s: largest amount with currency. */
				echo esc_html( sprintf( __( 'Store credit amount (up to %s)', 'dhyan-returns' ), (string) $dhyan_returns_form['max_txt'] ) );
				?>
				<span class="dhyan-returns-required" aria-hidden="true">*</span>
			</label>
			<input type="text" class="short" id="dhyan-returns-credit-amount" name="amount" value="<?php echo esc_attr( (string) $dhyan_returns_form['amount'] ); ?>" inputmode="decimal" autocomplete="off" required aria-required="true" aria-describedby="dhyan-returns-credit-amount-help<?php echo '' !== $dhyan_returns_error ? ' dhyan-returns-credit-amount-error' : ''; ?>"<?php echo '' !== $dhyan_returns_error ? ' aria-invalid="true"' : ''; ?>>
			<span class="description" id="dhyan-returns-credit-amount-help">
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: expiry sentence, for example "The coupon expires 30 days after it is issued." */
						__( 'A single-use coupon restricted to the order\'s billing email; the code is emailed to the customer. %s', 'dhyan-returns' ),
						(string) $dhyan_returns_form['expiry']
					)
				);
				?>
			</span>
			<?php if ( '' !== $dhyan_returns_error ) : ?>
				<span class="dhyan-returns-field-error" id="dhyan-returns-credit-amount-error"><?php echo esc_html( $dhyan_returns_error ); ?></span>
			<?php endif; ?>
		</p>
		<p class="dhyan-returns-confirm">
			<input type="checkbox" id="dhyan-returns-credit-confirm" name="confirm" value="1" required aria-required="true">
			<label for="dhyan-returns-credit-confirm">
				<?php esc_html_e( 'I have checked the amount. Issue the store credit now.', 'dhyan-returns' ); ?>
				<span class="dhyan-returns-required" aria-hidden="true">*</span>
			</label>
		</p>
		<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Issue store credit', 'dhyan-returns' ); ?></button></p>
	<?php endif; ?>
</form>
