<?php
/**
 * Email part: greeting (HTML).
 *
 * Override: yourtheme/woocommerce/dhyan-returns/emails/parts/greeting.php
 *
 * @package DhyanSoftware\Returns
 * @version 1.0.0
 *
 * @var WC_Order|null $order Order.
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;
?>
<p>
	<?php
	if ( $order instanceof WC_Order && '' !== $order->get_billing_first_name() ) {
		/* translators: %s: customer first name. */
		printf( esc_html__( 'Hi %s,', 'dhyan-returns' ), esc_html( $order->get_billing_first_name() ) );
	} else {
		esc_html_e( 'Hi,', 'dhyan-returns' );
	}
	?>
</p>
