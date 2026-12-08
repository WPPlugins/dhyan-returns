<?php
/**
 * Admin action form: reject (reason required).
 *
 * @package DhyanSoftware\Returns
 *
 * @var array<string, mixed> $dhyan_returns_form Form values (see Admin\RequestScreen).
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

$dhyan_returns_error = (string) ( $dhyan_returns_form['reason_error'] ?? '' );
$dhyan_returns_desc  = 'dhyan-returns-reject-reason-help' . ( '' !== $dhyan_returns_error ? ' dhyan-returns-reject-reason-error' : '' );
?>
<form class="dhyan-returns-action" method="post" action="<?php echo esc_url( (string) $dhyan_returns_form['action_url'] ); ?>">
	<h3><?php esc_html_e( 'Reject', 'dhyan-returns' ); ?></h3>
	<input type="hidden" name="action" value="<?php echo esc_attr( (string) $dhyan_returns_form['action'] ); ?>">
	<input type="hidden" name="request_id" value="<?php echo esc_attr( (string) $dhyan_returns_form['request_id'] ); ?>">
	<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( (string) $dhyan_returns_form['nonce_action'] ) ); ?>">
	<p class="<?php echo '' !== $dhyan_returns_error ? 'dhyan-returns-field--error' : ''; ?>">
		<label for="dhyan-returns-reject-reason">
			<?php esc_html_e( 'Reason for the customer', 'dhyan-returns' ); ?>
			<span class="dhyan-returns-required" aria-hidden="true">*</span>
		</label>
		<textarea class="large-text" id="dhyan-returns-reject-reason" name="reason" rows="3" maxlength="2000" required aria-required="true" aria-describedby="<?php echo esc_attr( $dhyan_returns_desc ); ?>"<?php echo '' !== $dhyan_returns_error ? ' aria-invalid="true"' : ''; ?>><?php echo esc_textarea( (string) ( $dhyan_returns_form['text'] ?? '' ) ); ?></textarea>
		<span class="description" id="dhyan-returns-reject-reason-help"><?php esc_html_e( 'Required. Sent to the customer in the rejection email.', 'dhyan-returns' ); ?></span>
		<?php if ( '' !== $dhyan_returns_error ) : ?>
			<span class="dhyan-returns-field-error" id="dhyan-returns-reject-reason-error"><?php echo esc_html( $dhyan_returns_error ); ?></span>
		<?php endif; ?>
	</p>
	<p><button type="submit" class="button"><?php esc_html_e( 'Reject request', 'dhyan-returns' ); ?></button></p>
</form>
