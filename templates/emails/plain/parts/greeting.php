<?php
/**
 * Email part: heading and greeting (plain text).
 *
 * Override: yourtheme/woocommerce/dhyan-returns/emails/plain/parts/greeting.php
 *
 * @package DhyanSoftware\Returns
 * @version 1.0.0
 *
 * @var WC_Order|null $order         Order.
 * @var string        $email_heading Heading.
 * @var bool          $greet         Whether to greet the customer.
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

echo "=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n";
echo esc_html( wp_strip_all_tags( $email_heading ) );
echo "\n=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n\n";

if ( ! $greet ) {
	return;
}

if ( $order instanceof WC_Order && '' !== $order->get_billing_first_name() ) {
	/* translators: %s: customer first name. */
	echo esc_html( sprintf( __( 'Hi %s,', 'dhyan-returns' ), $order->get_billing_first_name() ) ) . "\n\n";
} else {
	echo esc_html__( 'Hi,', 'dhyan-returns' ) . "\n\n";
}
