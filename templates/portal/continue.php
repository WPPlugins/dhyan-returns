<?php
/**
 * "Continue" form for an emailed link. Opening the link (a GET) never uses it
 * up: email scanners open links too. Only pressing Continue (a POST) does.
 *
 * Override: yourtheme/woocommerce/dhyan-returns/portal/continue.php
 *
 * @package DhyanSoftware\Returns
 * @version 1.0.0
 *
 * @var string $action_url Form handler URL.
 * @var string $action     admin-post action.
 * @var string $nonce      Nonce value.
 * @var int    $page_id    Current page ID.
 * @var string $token      Token from the link (format-checked).
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;
?>
<form class="dhyan-returns-form dhyan-returns-continue" method="post" action="<?php echo esc_url( $action_url ); ?>">
	<h2 class="dhyan-returns-title"><?php esc_html_e( 'Return items from your order', 'dhyan-returns' ); ?></h2>
	<p class="dhyan-returns-help"><?php esc_html_e( 'Press Continue to open your order and choose the items to return.', 'dhyan-returns' ); ?></p>
	<input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>">
	<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( $nonce ); ?>">
	<input type="hidden" name="page_id" value="<?php echo esc_attr( (string) $page_id ); ?>">
	<input type="hidden" name="token" value="<?php echo esc_attr( $token ); ?>">
	<p class="dhyan-returns-actions">
		<button type="submit" class="button wp-element-button dhyan-returns-button"><?php esc_html_e( 'Continue', 'dhyan-returns' ); ?></button>
	</p>
</form>
