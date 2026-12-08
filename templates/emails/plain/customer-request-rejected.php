<?php
/**
 * Customer email: return request rejected, with the reason (plain text).
 *
 * Override: yourtheme/woocommerce/dhyan-returns/emails/plain/customer-request-rejected.php
 *
 * @package DhyanSoftware\Returns
 * @version 1.1.0
 *
 * @var WC_Order|null        $order              Order.
 * @var string               $email_heading      Heading.
 * @var string               $additional_content Additional content (email settings).
 * @var WC_Email             $email              Email.
 * @var array<string, mixed> $view               request_number, order_number, resolution, status, type (request type; since 1.1.0), items, link, reason.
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

echo esc_html( sprintf( Wording::intro( 'customer-request-rejected', (string) ( $view['type'] ?? '' ) ), (string) $view['request_number'], (string) $view['order_number'] ) ) . "\n\n";

if ( '' !== (string) ( $view['reason'] ?? '' ) ) {
	echo esc_html__( 'Reason:', 'dhyan-returns' ) . "\n" . esc_html( (string) $view['reason'] ) . "\n\n";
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
