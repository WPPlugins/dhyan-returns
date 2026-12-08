<?php
/**
 * Admin action form: complete (an exchange, or a request whose refund or credit is recorded).
 *
 * @package DhyanSoftware\Returns
 *
 * @var array<string, mixed> $dhyan_returns_form Form values (see Admin\RequestScreen).
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

$dhyan_returns_exchange = ! empty( $dhyan_returns_form['exchange'] );
?>
<form class="dhyan-returns-action" method="post" action="<?php echo esc_url( (string) $dhyan_returns_form['action_url'] ); ?>">
	<h3><?php echo esc_html( $dhyan_returns_exchange ? __( 'Complete the exchange', 'dhyan-returns' ) : __( 'Complete', 'dhyan-returns' ) ); ?></h3>
	<input type="hidden" name="action" value="<?php echo esc_attr( (string) $dhyan_returns_form['action'] ); ?>">
	<input type="hidden" name="request_id" value="<?php echo esc_attr( (string) $dhyan_returns_form['request_id'] ); ?>">
	<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( (string) $dhyan_returns_form['nonce_action'] ) ); ?>">
	<?php if ( $dhyan_returns_exchange ) : ?>
		<p class="dhyan-returns-muted"><?php esc_html_e( 'Send the replacement to the customer yourself (for example with a new order), then complete the request here.', 'dhyan-returns' ); ?></p>
	<?php else : ?>
		<p class="dhyan-returns-muted"><?php esc_html_e( 'The refund or store credit of this request is recorded. Complete the request.', 'dhyan-returns' ); ?></p>
	<?php endif; ?>
	<p>
		<label for="dhyan-returns-complete-note"><?php echo esc_html( $dhyan_returns_exchange ? __( 'Note to the customer (optional)', 'dhyan-returns' ) : __( 'Private note (optional)', 'dhyan-returns' ) ); ?></label>
		<textarea class="large-text" id="dhyan-returns-complete-note" name="note" rows="2" maxlength="2000" aria-describedby="dhyan-returns-complete-note-help"><?php echo esc_textarea( (string) ( $dhyan_returns_form['text'] ?? '' ) ); ?></textarea>
		<span class="description" id="dhyan-returns-complete-note-help">
			<?php
			echo esc_html(
				$dhyan_returns_exchange
					? __( 'For example, the tracking number of the replacement. Sent in the completion email.', 'dhyan-returns' )
					: __( 'Only store staff see this note.', 'dhyan-returns' )
			);
			?>
		</span>
	</p>
	<p><button type="submit" class="button button-primary"><?php echo esc_html( $dhyan_returns_exchange ? __( 'Complete exchange', 'dhyan-returns' ) : __( 'Complete request', 'dhyan-returns' ) ); ?></button></p>
</form>
