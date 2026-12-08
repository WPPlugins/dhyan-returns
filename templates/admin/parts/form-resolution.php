<?php
/**
 * Admin action form: change the outcome.
 *
 * @package DhyanSoftware\Returns
 *
 * @var array<string, mixed> $dhyan_returns_form Form values (see Admin\RequestScreen).
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;
?>
<form class="dhyan-returns-action" method="post" action="<?php echo esc_url( (string) $dhyan_returns_form['action_url'] ); ?>">
	<h3><?php esc_html_e( 'Change the outcome', 'dhyan-returns' ); ?></h3>
	<input type="hidden" name="action" value="<?php echo esc_attr( (string) $dhyan_returns_form['action'] ); ?>">
	<input type="hidden" name="request_id" value="<?php echo esc_attr( (string) $dhyan_returns_form['request_id'] ); ?>">
	<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( (string) $dhyan_returns_form['nonce_action'] ) ); ?>">
	<p>
		<label for="dhyan-returns-resolution"><?php esc_html_e( 'New outcome', 'dhyan-returns' ); ?></label>
		<select id="dhyan-returns-resolution" name="resolution" aria-describedby="dhyan-returns-resolution-help">
			<?php foreach ( (array) $dhyan_returns_form['options'] as $dhyan_returns_value => $dhyan_returns_label ) : ?>
				<option value="<?php echo esc_attr( (string) $dhyan_returns_value ); ?>"><?php echo esc_html( (string) $dhyan_returns_label ); ?></option>
			<?php endforeach; ?>
		</select>
		<span class="description" id="dhyan-returns-resolution-help"><?php esc_html_e( 'For example, a refund instead of an exchange that is out of stock. Not possible once a refund or store credit is recorded.', 'dhyan-returns' ); ?></span>
	</p>
	<p><button type="submit" class="button"><?php esc_html_e( 'Change outcome', 'dhyan-returns' ); ?></button></p>
</form>
