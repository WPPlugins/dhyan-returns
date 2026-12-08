<?php
/**
 * Customer email: one-time link to the guest returns page (plain text).
 *
 * Override: yourtheme/woocommerce/dhyan-returns/emails/plain/customer-access-link.php
 *
 * The link is not in $view: print $email->get_link() with esc_url(). WooCommerce
 * turns its "&#038;" back into "&" when it builds the plain-text message.
 *
 * @package DhyanSoftware\Returns
 * @version 1.0.0
 *
 * @var WC_Order|null                                  $order              Order.
 * @var string                                         $email_heading      Heading.
 * @var string                                         $additional_content Additional content (email settings).
 * @var DhyanSoftware\Returns\Email\CustomerAccessLink $email              Email.
 * @var array<string, mixed>                           $view               order_number.
 */

declare( strict_types=1 );

use DhyanSoftware\Returns\Email\Emails;

defined( 'ABSPATH' ) || exit;

Emails::part(
	'plain/parts/greeting.php',
	array(
		'order'         => $order,
		'email_heading' => $email_heading,
		'greet'         => false,
	)
);

/* translators: %s: order number. */
echo esc_html( sprintf( __( 'You asked to return items from order #%s. Use the link below to see the order and choose what to return.', 'dhyan-returns' ), (string) $view['order_number'] ) ) . "\n\n";
echo esc_html__( 'Start your return:', 'dhyan-returns' ) . "\n" . esc_url( $email->get_link() ) . "\n\n";
echo esc_html__( 'The link works once and expires in 60 minutes. If you did not ask for it, you can ignore this email.', 'dhyan-returns' ) . "\n\n";

Emails::part(
	'plain/parts/footer.php',
	array(
		'link'               => '',
		'link_text'          => '',
		'additional_content' => $additional_content,
	)
);
