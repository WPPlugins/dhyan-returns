<?php
/**
 * One return request.
 *
 * Override: yourtheme/woocommerce/dhyan-returns/portal/request.php
 *
 * @package DhyanSoftware\Returns
 * @version 1.1.0
 *
 * @var int    $request_id   Request ID (for the extension action; since 1.1.0).
 * @var string $context      "account" or "guest" (since 1.1.0).
 * @var string $number       Request number (R-000123).
 * @var string $date         Date submitted.
 * @var string $order_number Order number.
 * @var string $status       Status label.
 * @var string $resolution   Outcome label.
 * @var array<int, array{name: string, qty: int, reason: string, comment: string}> $items Items.
 * @var array<int, array{date: string, datetime: string, text: string}> $messages The store's messages to the customer
 *                           (approval message, rejection reason, exchange note; plain text), oldest first (since 1.1.0).
 * @var string $help         "What happens next" line for the status ('' for none); for an approved request whose items
 *                           stay with the customer (refund only), "You do not need to send anything back.".
 * @var string $instructions Merchant return instructions (limited HTML; '' unless the request is approved and its items
 *                           have to be sent back).
 * @var string $address      Return address (plain text; '' unless the request is approved and its items have to be sent back).
 * @var string $back_url     Back link URL.
 * @var string $back_label   Back link text.
 * @var array<string, mixed> $end_session "End session" form values (empty in My Account).
 * @var array<string, mixed> $cancel      "Cancel request" form values (empty unless the request is still waiting for review).
 * @var array<string, string> $label      Return label download form values (empty unless the request is approved or received and
 *                                        the store attached a file; since 1.1.0).
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;
?>
<section class="dhyan-returns-request" aria-labelledby="dhyan-returns-request-title">
	<h2 class="dhyan-returns-title" id="dhyan-returns-request-title">
		<?php
		/* translators: %s: return request number. */
		echo esc_html( sprintf( __( 'Return request %s', 'dhyan-returns' ), $number ) );
		?>
	</h2>
	<dl class="dhyan-returns-summary">
		<dt><?php esc_html_e( 'Status', 'dhyan-returns' ); ?></dt>
		<dd><span class="dhyan-returns-status"><?php echo esc_html( $status ); ?></span></dd>
		<dt><?php esc_html_e( 'Order', 'dhyan-returns' ); ?></dt>
		<dd><?php echo esc_html( '#' . $order_number ); ?></dd>
		<dt><?php esc_html_e( 'Submitted', 'dhyan-returns' ); ?></dt>
		<dd><?php echo esc_html( $date ); ?></dd>
		<dt><?php esc_html_e( 'You asked for', 'dhyan-returns' ); ?></dt>
		<dd><?php echo esc_html( $resolution ); ?></dd>
	</dl>

	<table class="woocommerce-table shop_table shop_table_responsive dhyan-returns-items">
		<caption class="screen-reader-text"><?php esc_html_e( 'Items in this request', 'dhyan-returns' ); ?></caption>
		<thead>
			<tr>
				<th scope="col"><?php esc_html_e( 'Item', 'dhyan-returns' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Quantity', 'dhyan-returns' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Reason', 'dhyan-returns' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( $items as $dhyan_returns_item ) : ?>
				<tr>
					<td data-title="<?php esc_attr_e( 'Item', 'dhyan-returns' ); ?>">
						<?php echo esc_html( $dhyan_returns_item['name'] ); ?>
						<?php if ( '' !== $dhyan_returns_item['comment'] ) : ?>
							<p class="dhyan-returns-comment"><span class="dhyan-returns-comment__label"><?php esc_html_e( 'Your comment:', 'dhyan-returns' ); ?></span> <?php echo esc_html( $dhyan_returns_item['comment'] ); ?></p>
						<?php endif; ?>
					</td>
					<td data-title="<?php esc_attr_e( 'Quantity', 'dhyan-returns' ); ?>"><?php echo esc_html( (string) $dhyan_returns_item['qty'] ); ?></td>
					<td data-title="<?php esc_attr_e( 'Reason', 'dhyan-returns' ); ?>"><?php echo esc_html( $dhyan_returns_item['reason'] ); ?></td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>

	<?php if ( '' !== $help ) : ?>
		<p class="dhyan-returns-help"><?php echo esc_html( $help ); ?></p>
	<?php endif; ?>

	<?php if ( ! empty( $messages ) ) : ?>
		<div class="dhyan-returns-messages">
			<h3 class="dhyan-returns-subtitle" id="dhyan-returns-messages-title"><?php esc_html_e( 'Messages from the store', 'dhyan-returns' ); ?></h3>
			<ol class="dhyan-returns-messages__list" aria-labelledby="dhyan-returns-messages-title">
				<?php foreach ( $messages as $dhyan_returns_message ) : ?>
					<li class="dhyan-returns-messages__item">
						<p class="dhyan-returns-messages__date"><time datetime="<?php echo esc_attr( (string) $dhyan_returns_message['datetime'] ); ?>"><?php echo esc_html( (string) $dhyan_returns_message['date'] ); ?></time></p>
						<p class="dhyan-returns-messages__text"><?php echo nl2br( esc_html( (string) $dhyan_returns_message['text'] ) ); ?></p>
					</li>
				<?php endforeach; ?>
			</ol>
		</div>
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

	<?php if ( ! empty( $label ) ) : ?>
		<div class="dhyan-returns-label">
			<h3 class="dhyan-returns-subtitle"><?php esc_html_e( 'Return label or instructions', 'dhyan-returns' ); ?></h3>
			<p class="dhyan-returns-help"><?php esc_html_e( 'The store attached a file for sending your items back.', 'dhyan-returns' ); ?></p>
			<form class="dhyan-returns-label__form" method="post" action="<?php echo esc_url( (string) $label['action_url'] ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( (string) $label['action'] ); ?>">
				<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( (string) $label['nonce'] ); ?>">
				<input type="hidden" name="request" value="<?php echo esc_attr( (string) $label['request'] ); ?>">
				<button type="submit" class="button wp-element-button dhyan-returns-button"><?php esc_html_e( 'Download the file', 'dhyan-returns' ); ?></button>
			</form>
		</div>
	<?php endif; ?>

	<?php
	/**
	 * Fires on the customer's request page, after the return instructions and before the cancel form.
	 *
	 * The callback prints its own, escaped output.
	 *
	 * @since 1.1.0
	 *
	 * @param int    $request_id Request ID.
	 * @param string $context    "account" (My Account) or "guest" (guest returns page).
	 */
	do_action( 'dhyan_returns_portal_request_details', $request_id, $context );
	?>

	<?php if ( ! empty( $cancel ) ) : ?>
		<form class="dhyan-returns-cancel" method="post" action="<?php echo esc_url( (string) $cancel['action_url'] ); ?>" aria-labelledby="dhyan-returns-cancel-title">
			<h3 class="dhyan-returns-subtitle" id="dhyan-returns-cancel-title"><?php esc_html_e( 'Changed your mind?', 'dhyan-returns' ); ?></h3>
			<p class="dhyan-returns-help"><?php esc_html_e( 'You can cancel this request while we have not reviewed it yet.', 'dhyan-returns' ); ?></p>
			<input type="hidden" name="action" value="<?php echo esc_attr( (string) $cancel['action'] ); ?>">
			<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( (string) $cancel['nonce'] ); ?>">
			<input type="hidden" name="request" value="<?php echo esc_attr( (string) $cancel['request'] ); ?>">
			<input type="hidden" name="context" value="<?php echo esc_attr( (string) $cancel['context'] ); ?>">
			<input type="hidden" name="page_id" value="<?php echo esc_attr( (string) $cancel['page_id'] ); ?>">
			<button type="submit" class="button dhyan-returns-button dhyan-returns-button--secondary"><?php esc_html_e( 'Cancel request', 'dhyan-returns' ); ?></button>
		</form>
	<?php endif; ?>

	<p class="dhyan-returns-back"><a href="<?php echo esc_url( $back_url ); ?>"><?php echo esc_html( $back_label ); ?></a></p>

	<?php if ( array() !== $end_session ) : ?>
		<form class="dhyan-returns-end-session" method="post" action="<?php echo esc_url( (string) $end_session['action_url'] ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( (string) $end_session['action'] ); ?>">
			<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( (string) $end_session['nonce'] ); ?>">
			<input type="hidden" name="page_id" value="<?php echo esc_attr( (string) $end_session['page_id'] ); ?>">
			<button type="submit" class="button dhyan-returns-button dhyan-returns-button--secondary"><?php esc_html_e( 'End session', 'dhyan-returns' ); ?></button>
		</form>
	<?php endif; ?>
</section>
