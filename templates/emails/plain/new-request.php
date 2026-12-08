<?php
/**
 * Store email: new return request (plain text).
 *
 * Override: yourtheme/woocommerce/dhyan-returns/emails/plain/new-request.php
 *
 * No billing address, phone or customer email: the order screen has them.
 *
 * @package DhyanSoftware\Returns
 * @version 1.0.0
 *
 * @var WC_Order|null        $order              Order.
 * @var string               $email_heading      Heading.
 * @var string               $additional_content Additional content (email settings).
 * @var WC_Email             $email              Email.
 * @var array<string, mixed> $view               request_number, order_number, resolution, status, items (with comments), order_url, guest.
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

/* translators: 1: return request number, 2: order number. */
echo esc_html( sprintf( __( 'A customer submitted return request %1$s for order #%2$s.', 'dhyan-returns' ), (string) $view['request_number'], (string) $view['order_number'] ) ) . "\n";
/* translators: %s: requested outcome, for example "Refund". */
echo esc_html( sprintf( __( 'Requested outcome: %s', 'dhyan-returns' ), (string) $view['resolution'] ) ) . "\n";
echo ! empty( $view['guest'] ) ? esc_html__( 'Submitted as a guest (verified by the billing email).', 'dhyan-returns' ) : esc_html__( 'Submitted from the customer\'s account.', 'dhyan-returns' );
echo "\n\n";

Emails::part(
	'plain/parts/request-items.php',
	array(
		'items'         => $view['items'] ?? array(),
		'with_comments' => true,
	)
);
Emails::part(
	'plain/parts/footer.php',
	array(
		'link'               => (string) ( $view['order_url'] ?? '' ),
		'link_text'          => __( 'Open the order:', 'dhyan-returns' ),
		'additional_content' => $additional_content,
	)
);
