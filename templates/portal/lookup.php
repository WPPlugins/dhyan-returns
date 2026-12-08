<?php
/**
 * Guest lookup form: order number and billing email.
 *
 * Override: yourtheme/woocommerce/dhyan-returns/portal/lookup.php
 *
 * @package DhyanSoftware\Returns
 * @version 1.0.0
 *
 * @var string $action_url  Form handler URL.
 * @var string $action      admin-post action.
 * @var string $nonce       Nonce value.
 * @var int    $page_id     Current page ID.
 * @var string $account_url My Account → Returns URL for a logged-in visitor, otherwise ''.
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;
?>
<?php if ( '' !== $account_url ) : ?>
	<p class="dhyan-returns-account-link">
		<a href="<?php echo esc_url( $account_url ); ?>"><?php esc_html_e( 'See the returns of your account', 'dhyan-returns' ); ?></a>
	</p>
<?php endif; ?>
<form class="dhyan-returns-form dhyan-returns-lookup" method="post" action="<?php echo esc_url( $action_url ); ?>">
	<h2 class="dhyan-returns-title"><?php esc_html_e( 'Return items from an order', 'dhyan-returns' ); ?></h2>
	<p class="dhyan-returns-help" id="dhyan-returns-lookup-help"><?php esc_html_e( 'Enter your order number and the email address used for the order. We will email you a link to choose the items to return.', 'dhyan-returns' ); ?></p>
	<p class="form-row form-row-wide">
		<label for="dhyan-returns-order-number"><?php esc_html_e( 'Order number', 'dhyan-returns' ); ?>&nbsp;<span class="required" aria-hidden="true">*</span></label>
		<input type="text" class="input-text" id="dhyan-returns-order-number" name="order_number" required aria-required="true" autocomplete="off" inputmode="text" maxlength="64" aria-describedby="dhyan-returns-lookup-help">
	</p>
	<p class="form-row form-row-wide">
		<label for="dhyan-returns-email"><?php esc_html_e( 'Billing email', 'dhyan-returns' ); ?>&nbsp;<span class="required" aria-hidden="true">*</span></label>
		<input type="email" class="input-text" id="dhyan-returns-email" name="email" required aria-required="true" autocomplete="email" maxlength="254">
	</p>
	<input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>">
	<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( $nonce ); ?>">
	<input type="hidden" name="page_id" value="<?php echo esc_attr( (string) $page_id ); ?>">
	<p class="dhyan-returns-actions">
		<button type="submit" class="button wp-element-button dhyan-returns-button"><?php esc_html_e( 'Email me a link', 'dhyan-returns' ); ?></button>
	</p>
</form>
