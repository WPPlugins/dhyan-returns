<?php
/**
 * Customer email: return request received (plain text).
 *
 * Override: yourtheme/woocommerce/dhyan-returns/emails/plain/customer-request-received.php
 *
 * @package DhyanSoftware\Returns
 * @version 1.0.0
 *
 * @var WC_Order|null        $order              Order.
 * @var string               $email_heading      Heading.
 * @var string               $additional_content Additional content (email settings).
 * @var WC_Email             $email              Email.
 * @var array<string, mixed> $view               request_number, order_number, resolution, status, items, link.
 */

declare( strict_types=1 );

use DhyanSoftware\Returns\Email\Emails;

defined( 'ABSPATH' ) || exit;

Emails::part(
	'plain/parts/greeting.php',
	array(
		'order'         => $order,
		'email_heading' => $email_heading,
		'greet'         => true,
	)
);

/* translators: 1: return request number, 2: order number. */
echo esc_html( sprintf( __( 'We received your return request %1$s for order #%2$s. We will review it and email you when we have decided.', 'dhyan-returns' ), (string) $view['request_number'], (string) $view['order_number'] ) ) . "\n\n";
/* translators: %s: requested outcome, for example "Refund". */
echo esc_html( sprintf( __( 'Requested outcome: %s', 'dhyan-returns' ), (string) $view['resolution'] ) ) . "\n\n";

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
