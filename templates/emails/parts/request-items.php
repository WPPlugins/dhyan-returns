<?php
/**
 * Email part: the items of a return request (HTML).
 *
 * Override: yourtheme/woocommerce/dhyan-returns/emails/parts/request-items.php
 *
 * @package DhyanSoftware\Returns
 * @version 1.1.0
 *
 * @var array<int, array{name: string, qty: int, reason: string, comment: string}> $items         Lines.
 * @var bool                                                                       $with_comments Show the customer's comments (store email).
 * @var int                                                                        $request_id    Request ID (0 in previews; since 1.1.0).
 * @var string                                                                     $email_id      WooCommerce email ID, for example dhyan_returns_customer_request_approved (since 1.1.0).
 * @var bool                                                                       $plain_text    Whether this is the plain-text part (since 1.1.0).
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

$dhyan_returns_align = is_rtl() ? 'right' : 'left';

if ( array() !== $items ) :
	?>
<table class="td" cellspacing="0" cellpadding="6" border="1" style="width: 100%; margin-bottom: 24px;" role="presentation">
	<thead>
		<tr>
			<th class="td" scope="col" style="text-align: <?php echo esc_attr( $dhyan_returns_align ); ?>;"><?php esc_html_e( 'Item', 'dhyan-returns' ); ?></th>
			<th class="td" scope="col" style="text-align: <?php echo esc_attr( $dhyan_returns_align ); ?>;"><?php esc_html_e( 'Quantity', 'dhyan-returns' ); ?></th>
			<th class="td" scope="col" style="text-align: <?php echo esc_attr( $dhyan_returns_align ); ?>;"><?php esc_html_e( 'Reason', 'dhyan-returns' ); ?></th>
			<?php if ( $with_comments ) : ?>
				<th class="td" scope="col" style="text-align: <?php echo esc_attr( $dhyan_returns_align ); ?>;"><?php esc_html_e( 'Customer comment', 'dhyan-returns' ); ?></th>
			<?php endif; ?>
		</tr>
	</thead>
	<tbody>
		<?php foreach ( $items as $dhyan_returns_item ) : ?>
			<tr>
				<td class="td" style="text-align: <?php echo esc_attr( $dhyan_returns_align ); ?>;"><?php echo esc_html( (string) $dhyan_returns_item['name'] ); ?></td>
				<td class="td" style="text-align: <?php echo esc_attr( $dhyan_returns_align ); ?>;"><?php echo esc_html( (string) $dhyan_returns_item['qty'] ); ?></td>
				<td class="td" style="text-align: <?php echo esc_attr( $dhyan_returns_align ); ?>;"><?php echo esc_html( (string) $dhyan_returns_item['reason'] ); ?></td>
				<?php if ( $with_comments ) : ?>
					<td class="td" style="text-align: <?php echo esc_attr( $dhyan_returns_align ); ?>; white-space: pre-wrap;"><?php echo esc_html( (string) $dhyan_returns_item['comment'] ); ?></td>
				<?php endif; ?>
			</tr>
		<?php endforeach; ?>
	</tbody>
</table>
	<?php
endif;

/**
 * Fires in the plugin's emails after the items of the request.
 *
 * Print HTML or plain text to match `$plain_text`; the callback escapes its
 * own output. Not fired in email previews.
 *
 * @since 1.1.0
 *
 * @param int    $request_id Request ID.
 * @param string $email_id   WooCommerce email ID.
 * @param bool   $plain_text Whether this is the plain-text part.
 */
if ( $request_id > 0 ) {
	do_action( 'dhyan_returns_email_request_details', $request_id, $email_id, $plain_text );
}
