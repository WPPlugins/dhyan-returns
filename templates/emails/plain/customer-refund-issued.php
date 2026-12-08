<?php
/**
 * Customer email: refund issued (plain text).
 *
 * Override: yourtheme/woocommerce/dhyan-returns/emails/plain/customer-refund-issued.php
 *
 * @package DhyanSoftware\Returns
 * @version 1.1.0
 *
 * @var WC_Order|null        $order              Order.
 * @var string               $email_heading      Heading.
 * @var string               $additional_content Additional content (email settings).
 * @var WC_Email             $email              Email.
 * @var array<string, mixed> $view               request_number, order_number, resolution, status, type (request type; since 1.1.0), items, link, amount, gateway.
 */

declare( strict_types=1 );

use DhyanSoftware\Returns\Email\Emails;
use DhyanSoftware\Returns\Email\Wording;

defined( 'ABSPATH' ) || exit;

Emails::part(
	'plain/parts/greeting.php',
	array(
		'order'         => $order,
		'email_heading' => $email_heading,
		'greet'         => true,
	)
);

echo esc_html( sprintf( Wording::intro( 'customer-refund-issued', (string) ( $view['type'] ?? '' ) ), (string) $view['amount'], (string) $view['request_number'], (string) $view['order_number'] ) ) . "\n\n";

if ( ! empty( $view['gateway'] ) ) {
	echo esc_html__( 'The money has been refunded to your original payment method. Depending on your bank, it can take a few days to show.', 'dhyan-returns' ) . "\n\n";
} else {
	echo esc_html__( 'The refund is recorded; the store will pay you back outside the online payment.', 'dhyan-returns' ) . "\n\n";
}

Emails::part(
	'plain/parts/request-items.php',
	array(
		'items'         => $view['items'] ?? array(),
		'with_comments' => false,
	)
);
Emails::part(
	'plain/parts/footer.php',
	array(
		'link'               => (string) ( $view['link'] ?? '' ),
		'link_text'          => __( 'View your return request:', 'dhyan-returns' ),
		'additional_content' => $additional_content,
	)
);
