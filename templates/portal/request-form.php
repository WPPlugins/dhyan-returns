<?php
/**
 * Return request form for one order.
 *
 * Override: yourtheme/woocommerce/dhyan-returns/portal/request-form.php
 *
 * @package DhyanSoftware\Returns
 * @version 1.1.0
 *
 * @var string $action_url       Form handler URL.
 * @var string $action           admin-post action.
 * @var string $nonce            Nonce value.
 * @var int    $order_id         Order ID.
 * @var \WC_Order $order          The order (for the extension actions; since 1.1.0).
 * @var string $context          "account" or "guest".
 * @var int    $page_id          Guest page ID (0 in My Account).
 * @var string $order_number     Order number.
 * @var string $order_date       Order date.
 * @var bool   $eligible         Whether anything can be returned.
 * @var string $order_message    Why nothing can be returned ('' when eligible).
 * @var string $window_ends      Last day to ask for a return ('' when unlimited).
 * @var array<int, array{item_id: int, name: string, ordered: int, max_qty: int, qty_id: string, reason_id: string, comment_id: string, qty_error: string, reason_error: string, comment_error: string, qty_value: int, reason_value: string, comment_value: string}> $lines Lines that can be returned (values refilled once after a validation error).
 * @var array<int, array{name: string, reason_text: string}> $blocked Lines that cannot be returned, with the reason in words.
 * @var array<int, array{code: string, label: string}>             $reasons          Return reasons.
 * @var array<int, array{code: string, label: string, description: string, id: string}> $resolutions Outcomes (description since 1.1.0, '' when none).
 * @var string $resolution_error Error for the outcome group ('' if none).
 * @var string $resolution_value Outcome chosen before a validation error ('' if none).
 * @var string $policy_url       Return policy page URL ('' if none).
 * @var string $instructions     Merchant return instructions (limited HTML).
 * @var string $address          Return address (plain text).
 * @var array<int, array{number: string, date: string, status: string, url: string}> $requests Existing requests of the order.
 * @var string $back_url         My Account → Returns URL ('' for guests).
 * @var array<string, mixed> $end_session "End session" form values (empty in My Account).
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;
?>
<section class="dhyan-returns-order" aria-labelledby="dhyan-returns-order-title">
	<h2 class="dhyan-returns-title" id="dhyan-returns-order-title">
		<?php
		/* translators: %s: order number. */
		echo esc_html( sprintf( __( 'Return items from order #%s', 'dhyan-returns' ), $order_number ) );
		?>
	</h2>
	<p class="dhyan-returns-meta">
		<?php
		/* translators: %s: order date. */
		echo esc_html( sprintf( __( 'Ordered on %s', 'dhyan-returns' ), $order_date ) );
		?>
		<?php if ( '' !== $window_ends && $eligible ) : ?>
			<br>
			<?php
			/* translators: %s: date. */
			echo esc_html( sprintf( __( 'You can ask for a return until %s.', 'dhyan-returns' ), $window_ends ) );
			?>
		<?php endif; ?>
	</p>

	<?php if ( ! $eligible ) : ?>
		<div class="woocommerce-info dhyan-returns-notice" role="status"><?php echo esc_html( $order_message ); ?></div>
	<?php else : ?>
		<form class="dhyan-returns-form dhyan-returns-request-form" method="post" action="<?php echo esc_url( $action_url ); ?>" enctype="multipart/form-data">
			<?php foreach ( $lines as $dhyan_returns_line ) : ?>
				<fieldset class="dhyan-returns-item">
					<legend class="dhyan-returns-item__name">
						<?php echo esc_html( $dhyan_returns_line['name'] ); ?>
						<span class="dhyan-returns-item__ordered">
							<?php
							/* translators: %d: quantity ordered. */
							echo esc_html( sprintf( _n( '(%d ordered)', '(%d ordered)', $dhyan_returns_line['ordered'], 'dhyan-returns' ), $dhyan_returns_line['ordered'] ) );
							?>
						</span>
					</legend>

					<p class="form-row dhyan-returns-field<?php echo '' !== $dhyan_returns_line['qty_error'] ? ' dhyan-returns-field--error woocommerce-invalid' : ''; ?>">
						<label for="<?php echo esc_attr( $dhyan_returns_line['qty_id'] ); ?>">
							<?php
							/* translators: %d: most units that can be returned. */
							echo esc_html( sprintf( __( 'Quantity to return (0 to %d)', 'dhyan-returns' ), $dhyan_returns_line['max_qty'] ) );
							?>
						</label>
						<input type="number" class="input-text dhyan-returns-qty" id="<?php echo esc_attr( $dhyan_returns_line['qty_id'] ); ?>" name="lines[<?php echo esc_attr( (string) $dhyan_returns_line['item_id'] ); ?>][qty]" value="<?php echo esc_attr( (string) $dhyan_returns_line['qty_value'] ); ?>" min="0" max="<?php echo esc_attr( (string) $dhyan_returns_line['max_qty'] ); ?>" step="1" inputmode="numeric"
							<?php if ( '' !== $dhyan_returns_line['qty_error'] ) : ?>
								aria-invalid="true" aria-describedby="<?php echo esc_attr( $dhyan_returns_line['qty_id'] . '-error' ); ?>"
							<?php endif; ?>
						>
						<?php if ( '' !== $dhyan_returns_line['qty_error'] ) : ?>
							<span class="dhyan-returns-field-error" id="<?php echo esc_attr( $dhyan_returns_line['qty_id'] . '-error' ); ?>"><?php echo esc_html( $dhyan_returns_line['qty_error'] ); ?></span>
						<?php endif; ?>
					</p>

					<p class="form-row dhyan-returns-field<?php echo '' !== $dhyan_returns_line['reason_error'] ? ' dhyan-returns-field--error woocommerce-invalid' : ''; ?>">
						<label for="<?php echo esc_attr( $dhyan_returns_line['reason_id'] ); ?>"><?php esc_html_e( 'Reason', 'dhyan-returns' ); ?></label>
						<select id="<?php echo esc_attr( $dhyan_returns_line['reason_id'] ); ?>" name="lines[<?php echo esc_attr( (string) $dhyan_returns_line['item_id'] ); ?>][reason]"
							<?php if ( '' !== $dhyan_returns_line['reason_error'] ) : ?>
								aria-invalid="true" aria-describedby="<?php echo esc_attr( $dhyan_returns_line['reason_id'] . '-error' ); ?>"
							<?php endif; ?>
						>
							<option value=""><?php esc_html_e( 'Choose a reason', 'dhyan-returns' ); ?></option>
							<?php foreach ( $reasons as $dhyan_returns_reason ) : ?>
								<option value="<?php echo esc_attr( $dhyan_returns_reason['code'] ); ?>"<?php selected( $dhyan_returns_line['reason_value'], $dhyan_returns_reason['code'] ); ?>><?php echo esc_html( $dhyan_returns_reason['label'] ); ?></option>
							<?php endforeach; ?>
						</select>
						<?php if ( '' !== $dhyan_returns_line['reason_error'] ) : ?>
							<span class="dhyan-returns-field-error" id="<?php echo esc_attr( $dhyan_returns_line['reason_id'] . '-error' ); ?>"><?php echo esc_html( $dhyan_returns_line['reason_error'] ); ?></span>
						<?php endif; ?>
					</p>

					<p class="form-row dhyan-returns-field<?php echo '' !== $dhyan_returns_line['comment_error'] ? ' dhyan-returns-field--error woocommerce-invalid' : ''; ?>">
						<label for="<?php echo esc_attr( $dhyan_returns_line['comment_id'] ); ?>"><?php esc_html_e( 'Comment (optional)', 'dhyan-returns' ); ?></label>
						<textarea class="input-text" id="<?php echo esc_attr( $dhyan_returns_line['comment_id'] ); ?>" name="lines[<?php echo esc_attr( (string) $dhyan_returns_line['item_id'] ); ?>][comment]" rows="3" maxlength="1000"
							<?php if ( '' !== $dhyan_returns_line['comment_error'] ) : ?>
								aria-invalid="true" aria-describedby="<?php echo esc_attr( $dhyan_returns_line['comment_id'] . '-error' ); ?>"
							<?php endif; ?>
						><?php echo esc_textarea( $dhyan_returns_line['comment_value'] ); ?></textarea>
						<?php if ( '' !== $dhyan_returns_line['comment_error'] ) : ?>
							<span class="dhyan-returns-field-error" id="<?php echo esc_attr( $dhyan_returns_line['comment_id'] . '-error' ); ?>"><?php echo esc_html( $dhyan_returns_line['comment_error'] ); ?></span>
						<?php endif; ?>
					</p>
					<?php
					/**
					 * Fires inside each item of the return request form, after the comment field.
					 *
					 * Print extra fields for this line; the callback escapes its own output.
					 * The form is sent as multipart/form-data.
					 *
					 * @since 1.1.0
					 *
					 * @param int       $order_item_id Order item ID.
					 * @param \WC_Order $order         Order.
					 */
					do_action( 'dhyan_returns_portal_line_fields', (int) $dhyan_returns_line['item_id'], $order );
					?>
				</fieldset>
			<?php endforeach; ?>

			<fieldset class="dhyan-returns-resolutions<?php echo '' !== $resolution_error ? ' dhyan-returns-field--error' : ''; ?>"
				<?php if ( '' !== $resolution_error ) : ?>
					aria-describedby="dhyan-returns-resolution-error"
				<?php endif; ?>
			>
				<legend><?php esc_html_e( 'What would you like instead?', 'dhyan-returns' ); ?></legend>
				<?php if ( '' !== $resolution_error ) : ?>
					<span class="dhyan-returns-field-error" id="dhyan-returns-resolution-error"><?php echo esc_html( $resolution_error ); ?></span>
				<?php endif; ?>
				<?php foreach ( $resolutions as $dhyan_returns_resolution ) : ?>
					<p class="dhyan-returns-choice">
						<input type="radio" id="<?php echo esc_attr( $dhyan_returns_resolution['id'] ); ?>" name="resolution" value="<?php echo esc_attr( $dhyan_returns_resolution['code'] ); ?>" required<?php echo 1 === count( $resolutions ) || $resolution_value === $dhyan_returns_resolution['code'] ? ' checked' : ''; ?><?php echo '' !== $resolution_error ? ' aria-invalid="true"' : ''; ?><?php echo '' !== ( $dhyan_returns_resolution['description'] ) ? ' aria-describedby="' . esc_attr( $dhyan_returns_resolution['id'] . '-description' ) . '"' : ''; ?>>
						<label for="<?php echo esc_attr( $dhyan_returns_resolution['id'] ); ?>"><?php echo esc_html( $dhyan_returns_resolution['label'] ); ?></label>
						<?php if ( '' !== ( $dhyan_returns_resolution['description'] ) ) : ?>
							<span class="dhyan-returns-choice__description" id="<?php echo esc_attr( $dhyan_returns_resolution['id'] . '-description' ); ?>"><?php echo esc_html( $dhyan_returns_resolution['description'] ); ?></span>
						<?php endif; ?>
					</p>
				<?php endforeach; ?>
			</fieldset>

			<?php
			/**
			 * Fires on the return request form after the outcome choices, before the hidden fields.
			 *
			 * Print extra fields for the whole request; the callback escapes its own output.
			 * The form is sent as multipart/form-data.
			 *
			 * @since 1.1.0
			 *
			 * @param \WC_Order $order Order.
			 */
			do_action( 'dhyan_returns_portal_form_fields', $order );
			?>

			<?php if ( '' !== $policy_url ) : ?>
				<p class="dhyan-returns-policy"><a href="<?php echo esc_url( $policy_url ); ?>"><?php esc_html_e( 'Read our return policy', 'dhyan-returns' ); ?></a></p>
			<?php endif; ?>

			<input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>">
			<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( $nonce ); ?>">
			<input type="hidden" name="order_id" value="<?php echo esc_attr( (string) $order_id ); ?>">
			<input type="hidden" name="context" value="<?php echo esc_attr( $context ); ?>">
			<input type="hidden" name="page_id" value="<?php echo esc_attr( (string) $page_id ); ?>">
			<p class="dhyan-returns-actions">
				<button type="submit" class="button wp-element-button dhyan-returns-button"><?php esc_html_e( 'Submit return request', 'dhyan-returns' ); ?></button>
			</p>
		</form>
	<?php endif; ?>

	<?php if ( array() !== $blocked ) : ?>
		<h3 class="dhyan-returns-subtitle"><?php esc_html_e( 'Items that cannot be returned', 'dhyan-returns' ); ?></h3>
		<ul class="dhyan-returns-blocked">
			<?php foreach ( $blocked as $dhyan_returns_line ) : ?>
				<li><strong><?php echo esc_html( $dhyan_returns_line['name'] ); ?></strong> — <?php echo esc_html( $dhyan_returns_line['reason_text'] ); ?></li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>

	<?php if ( '' !== $instructions || '' !== $address ) : ?>
		<div class="dhyan-returns-instructions">
			<h3 class="dhyan-returns-subtitle"><?php esc_html_e( 'How to send items back', 'dhyan-returns' ); ?></h3>
			<?php if ( '' !== $instructions ) : ?>
				<div class="dhyan-returns-instructions__text"><?php echo wp_kses_post( $instructions ); ?></div>
			<?php endif; ?>
			<?php if ( '' !== $address ) : ?>
				<address class="dhyan-returns-address"><?php echo esc_html( $address ); ?></address>
			<?php endif; ?>
		</div>
	<?php endif; ?>

	<?php if ( array() !== $requests ) : ?>
		<h3 class="dhyan-returns-subtitle"><?php esc_html_e( 'Return requests for this order', 'dhyan-returns' ); ?></h3>
		<ul class="dhyan-returns-requests">
			<?php foreach ( $requests as $dhyan_returns_request ) : ?>
				<li>
					<a href="<?php echo esc_url( $dhyan_returns_request['url'] ); ?>"><?php echo esc_html( $dhyan_returns_request['number'] ); ?></a>
					— <?php echo esc_html( $dhyan_returns_request['date'] ); ?>
					— <span class="dhyan-returns-status"><?php echo esc_html( $dhyan_returns_request['status'] ); ?></span>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>

	<?php if ( '' !== $back_url ) : ?>
		<p class="dhyan-returns-back"><a href="<?php echo esc_url( $back_url ); ?>"><?php esc_html_e( 'All returns', 'dhyan-returns' ); ?></a></p>
	<?php endif; ?>

	<?php if ( array() !== $end_session ) : ?>
		<form class="dhyan-returns-end-session" method="post" action="<?php echo esc_url( (string) $end_session['action_url'] ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( (string) $end_session['action'] ); ?>">
			<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( (string) $end_session['nonce'] ); ?>">
			<input type="hidden" name="page_id" value="<?php echo esc_attr( (string) $end_session['page_id'] ); ?>">
			<button type="submit" class="button dhyan-returns-button dhyan-returns-button--secondary"><?php esc_html_e( 'End session', 'dhyan-returns' ); ?></button>
		</form>
	<?php endif; ?>
</section>
