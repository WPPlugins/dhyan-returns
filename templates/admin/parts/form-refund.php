<?php
/**
 * Admin action form: refund through WooCommerce.
 *
 * Every value is checked again on the server (RefundForm, then
 * RefundService against the unfiltered maximum under the order lock);
 * nothing here is computed in JavaScript.
 *
 * @package DhyanSoftware\Returns
 *
 * @var array<string, mixed> $dhyan_returns_form Form values (see Admin\RequestScreen).
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;
?>
<form class="dhyan-returns-action dhyan-returns-action--money" method="post" action="<?php echo esc_url( (string) $dhyan_returns_form['action_url'] ); ?>">
	<h3><?php esc_html_e( 'Refund', 'dhyan-returns' ); ?></h3>
	<?php if ( ! empty( $dhyan_returns_form['unavailable'] ) ) : ?>
		<p><?php esc_html_e( 'The order of this request no longer exists, so nothing can be refunded here.', 'dhyan-returns' ); ?></p>
	<?php else : ?>
		<input type="hidden" name="action" value="<?php echo esc_attr( (string) $dhyan_returns_form['action'] ); ?>">
		<input type="hidden" name="request_id" value="<?php echo esc_attr( (string) $dhyan_returns_form['request_id'] ); ?>">
		<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( (string) $dhyan_returns_form['nonce_action'] ) ); ?>">

		<?php foreach ( (array) $dhyan_returns_form['lines'] as $dhyan_returns_line ) : ?>
			<fieldset class="dhyan-returns-refund-line">
				<legend><?php echo esc_html( (string) $dhyan_returns_line['name'] ); ?></legend>
				<?php if ( (int) $dhyan_returns_line['max_qty'] < 1 ) : ?>
					<p class="dhyan-returns-muted"><?php esc_html_e( 'Nothing is left to refund for this item.', 'dhyan-returns' ); ?></p>
				<?php else : ?>
					<?php
					$dhyan_returns_item = (string) $dhyan_returns_line['item_id'];
					$dhyan_returns_qerr = (string) $dhyan_returns_line['qty_error'];
					$dhyan_returns_terr = (string) $dhyan_returns_line['tot_error'];
					$dhyan_returns_qid  = (string) $dhyan_returns_line['qty_id'];
					$dhyan_returns_tid  = (string) $dhyan_returns_line['total_id'];
					?>
					<p class="<?php echo '' !== $dhyan_returns_qerr ? 'dhyan-returns-field--error' : ''; ?>">
						<label for="<?php echo esc_attr( $dhyan_returns_qid ); ?>">
							<?php
							/* translators: %d: most units that can be refunded. */
							echo esc_html( sprintf( __( 'Quantity to refund (0 to %d)', 'dhyan-returns' ), (int) $dhyan_returns_line['max_qty'] ) );
							?>
						</label>
						<input type="number" class="small-text" id="<?php echo esc_attr( $dhyan_returns_qid ); ?>" name="lines[<?php echo esc_attr( $dhyan_returns_item ); ?>][qty]" value="<?php echo esc_attr( (string) $dhyan_returns_line['qty'] ); ?>" min="0" max="<?php echo esc_attr( (string) $dhyan_returns_line['max_qty'] ); ?>" step="1" inputmode="numeric"<?php echo '' !== $dhyan_returns_qerr ? ' aria-invalid="true" aria-describedby="' . esc_attr( $dhyan_returns_qid . '-error' ) . '"' : ''; ?>>
						<?php if ( '' !== $dhyan_returns_qerr ) : ?>
							<span class="dhyan-returns-field-error" id="<?php echo esc_attr( $dhyan_returns_qid . '-error' ); ?>"><?php echo esc_html( $dhyan_returns_qerr ); ?></span>
						<?php endif; ?>
					</p>
					<p class="<?php echo '' !== $dhyan_returns_terr ? 'dhyan-returns-field--error' : ''; ?>">
						<label for="<?php echo esc_attr( $dhyan_returns_tid ); ?>">
							<?php
							/* translators: %s: largest amount with currency. */
							echo esc_html( sprintf( __( 'Amount excluding tax (up to %s)', 'dhyan-returns' ), (string) $dhyan_returns_line['max_total'] ) );
							?>
						</label>
						<input type="text" class="short" id="<?php echo esc_attr( $dhyan_returns_tid ); ?>" name="lines[<?php echo esc_attr( $dhyan_returns_item ); ?>][total]" value="<?php echo esc_attr( (string) $dhyan_returns_line['total'] ); ?>" inputmode="decimal" autocomplete="off"<?php echo '' !== $dhyan_returns_terr ? ' aria-invalid="true" aria-describedby="' . esc_attr( $dhyan_returns_tid . '-error' ) . '"' : ''; ?>>
						<?php if ( '' !== $dhyan_returns_terr ) : ?>
							<span class="dhyan-returns-field-error" id="<?php echo esc_attr( $dhyan_returns_tid . '-error' ); ?>"><?php echo esc_html( $dhyan_returns_terr ); ?></span>
						<?php endif; ?>
					</p>
					<?php foreach ( (array) $dhyan_returns_line['taxes'] as $dhyan_returns_tax ) : ?>
						<?php
						$dhyan_returns_xid  = (string) $dhyan_returns_tax['id'];
						$dhyan_returns_xerr = (string) $dhyan_returns_tax['error'];
						?>
						<p class="<?php echo '' !== $dhyan_returns_xerr ? 'dhyan-returns-field--error' : ''; ?>">
							<label for="<?php echo esc_attr( $dhyan_returns_xid ); ?>">
								<?php
								/* translators: 1: tax name, 2: largest amount with currency. */
								echo esc_html( sprintf( __( '%1$s (up to %2$s)', 'dhyan-returns' ), (string) $dhyan_returns_tax['label'], (string) $dhyan_returns_tax['max_txt'] ) );
								?>
							</label>
							<input type="text" class="short" id="<?php echo esc_attr( $dhyan_returns_xid ); ?>" name="lines[<?php echo esc_attr( $dhyan_returns_item ); ?>][tax][<?php echo esc_attr( (string) $dhyan_returns_tax['rate_id'] ); ?>]" value="<?php echo esc_attr( (string) $dhyan_returns_tax['value'] ); ?>" inputmode="decimal" autocomplete="off"<?php echo '' !== $dhyan_returns_xerr ? ' aria-invalid="true" aria-describedby="' . esc_attr( $dhyan_returns_xid . '-error' ) . '"' : ''; ?>>
							<?php if ( '' !== $dhyan_returns_xerr ) : ?>
								<span class="dhyan-returns-field-error" id="<?php echo esc_attr( $dhyan_returns_xid . '-error' ); ?>"><?php echo esc_html( $dhyan_returns_xerr ); ?></span>
							<?php endif; ?>
						</p>
					<?php endforeach; ?>
					<p>
						<input type="checkbox" id="<?php echo esc_attr( 'dhyan-returns-refund-restock-' . $dhyan_returns_item ); ?>" name="lines[<?php echo esc_attr( $dhyan_returns_item ); ?>][restock]" value="1"<?php checked( ! empty( $dhyan_returns_line['restock'] ) ); ?>>
						<label for="<?php echo esc_attr( 'dhyan-returns-refund-restock-' . $dhyan_returns_item ); ?>"><?php esc_html_e( 'Return the refunded units to stock', 'dhyan-returns' ); ?></label>
					</p>
				<?php endif; ?>
			</fieldset>
		<?php endforeach; ?>

		<?php if ( ! empty( $dhyan_returns_form['shipping_show'] ) ) : ?>
			<?php $dhyan_returns_serr = (string) $dhyan_returns_form['shipping_err']; ?>
			<p class="<?php echo '' !== $dhyan_returns_serr ? 'dhyan-returns-field--error' : ''; ?>">
				<label for="dhyan-returns-refund-shipping">
					<?php
					/* translators: %s: largest amount with currency. */
					echo esc_html( sprintf( __( 'Shipping to refund, excluding tax (up to %s)', 'dhyan-returns' ), (string) $dhyan_returns_form['shipping_txt'] ) );
					?>
				</label>
				<input type="text" class="short" id="dhyan-returns-refund-shipping" name="shipping" value="<?php echo esc_attr( (string) ( $dhyan_returns_form['shipping_value'] ?? '0' ) ); ?>" inputmode="decimal" autocomplete="off" aria-describedby="dhyan-returns-refund-shipping-help<?php echo '' !== $dhyan_returns_serr ? ' dhyan-returns-refund-shipping-error' : ''; ?>"<?php echo '' !== $dhyan_returns_serr ? ' aria-invalid="true"' : ''; ?>>
				<span class="description" id="dhyan-returns-refund-shipping-help"><?php esc_html_e( 'Its tax is added in proportion.', 'dhyan-returns' ); ?></span>
				<?php if ( '' !== $dhyan_returns_serr ) : ?>
					<span class="dhyan-returns-field-error" id="dhyan-returns-refund-shipping-error"><?php echo esc_html( $dhyan_returns_serr ); ?></span>
				<?php endif; ?>
			</p>
		<?php endif; ?>

		<p class="dhyan-returns-totals">
			<?php
			/* translators: 1: proposed refund with currency, 2: amount the order can still refund. */
			echo esc_html( sprintf( __( 'Proposed for these items: %1$s including tax. The order can still refund up to %2$s.', 'dhyan-returns' ), (string) $dhyan_returns_form['proposed'], (string) $dhyan_returns_form['remaining'] ) );
			?>
		</p>

		<?php if ( '' !== $dhyan_returns_form['gateway_title'] ) : ?>
			<p>
				<input type="checkbox" id="dhyan-returns-refund-payment" name="refund_payment" value="1"<?php checked( ! array_key_exists( 'refund_payment', $dhyan_returns_form ) || ! empty( $dhyan_returns_form['refund_payment'] ) ); ?>>
				<label for="dhyan-returns-refund-payment">
					<?php
					/* translators: %s: payment method title. */
					echo esc_html( sprintf( __( 'Refund the money through %s', 'dhyan-returns' ), (string) $dhyan_returns_form['gateway_title'] ) );
					?>
				</label>
			</p>
		<?php else : ?>
			<p class="dhyan-returns-muted"><?php esc_html_e( 'The payment method of this order cannot refund automatically. WooCommerce records the refund; pay the customer back outside WooCommerce.', 'dhyan-returns' ); ?></p>
		<?php endif; ?>

		<p class="dhyan-returns-confirm">
			<input type="checkbox" id="dhyan-returns-refund-confirm" name="confirm" value="1" required aria-required="true">
			<label for="dhyan-returns-refund-confirm">
				<?php esc_html_e( 'I have checked the amounts. Create the refund now.', 'dhyan-returns' ); ?>
				<span class="dhyan-returns-required" aria-hidden="true">*</span>
			</label>
		</p>
		<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Refund', 'dhyan-returns' ); ?></button></p>
	<?php endif; ?>
</form>
