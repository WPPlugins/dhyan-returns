<?php
/**
 * Admin action form: mark the items as received.
 *
 * @package DhyanSoftware\Returns
 *
 * @var array<string, mixed> $dhyan_returns_form Form values (see Admin\RequestScreen).
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;
?>
<form class="dhyan-returns-action" method="post" action="<?php echo esc_url( (string) $dhyan_returns_form['action_url'] ); ?>">
	<h3><?php esc_html_e( 'Items received', 'dhyan-returns' ); ?></h3>
	<input type="hidden" name="action" value="<?php echo esc_attr( (string) $dhyan_returns_form['action'] ); ?>">
	<input type="hidden" name="request_id" value="<?php echo esc_attr( (string) $dhyan_returns_form['request_id'] ); ?>">
	<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( (string) $dhyan_returns_form['nonce_action'] ) ); ?>">
	<p>
		<label for="dhyan-returns-receive-note"><?php esc_html_e( 'Private note (optional)', 'dhyan-returns' ); ?></label>
		<textarea class="large-text" id="dhyan-returns-receive-note" name="note" rows="2" maxlength="2000" aria-describedby="dhyan-returns-receive-note-help"><?php echo esc_textarea( (string) ( $dhyan_returns_form['text'] ?? '' ) ); ?></textarea>
		<span class="description" id="dhyan-returns-receive-note-help"><?php esc_html_e( 'Only store staff see this note, for example the condition of the items.', 'dhyan-returns' ); ?></span>
	</p>
	<p><button type="submit" class="button"><?php esc_html_e( 'Mark items as received', 'dhyan-returns' ); ?></button></p>
</form>
