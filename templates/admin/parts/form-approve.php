<?php
/**
 * Admin action form: approve.
 *
 * @package DhyanSoftware\Returns
 *
 * @var array<string, mixed> $dhyan_returns_form Form values (see Admin\RequestScreen).
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;
?>
<form class="dhyan-returns-action" method="post" action="<?php echo esc_url( (string) $dhyan_returns_form['action_url'] ); ?>">
	<h3><?php esc_html_e( 'Approve', 'dhyan-returns' ); ?></h3>
	<input type="hidden" name="action" value="<?php echo esc_attr( (string) $dhyan_returns_form['action'] ); ?>">
	<input type="hidden" name="request_id" value="<?php echo esc_attr( (string) $dhyan_returns_form['request_id'] ); ?>">
	<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( (string) $dhyan_returns_form['nonce_action'] ) ); ?>">
	<p>
		<label for="dhyan-returns-approve-message"><?php esc_html_e( 'Message to the customer (optional)', 'dhyan-returns' ); ?></label>
		<textarea class="large-text" id="dhyan-returns-approve-message" name="message" rows="3" maxlength="2000" aria-describedby="dhyan-returns-approve-message-help"><?php echo esc_textarea( (string) ( $dhyan_returns_form['text'] ?? '' ) ); ?></textarea>
		<span class="description" id="dhyan-returns-approve-message-help"><?php esc_html_e( 'Sent in the approval email together with your return instructions.', 'dhyan-returns' ); ?></span>
	</p>
	<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Approve request', 'dhyan-returns' ); ?></button></p>
</form>
