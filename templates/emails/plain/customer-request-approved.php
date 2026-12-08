<?php
/**
 * Customer email: return request approved, with the return instructions (plain text).
 *
 * Override: yourtheme/woocommerce/dhyan-returns/emails/plain/customer-request-approved.php
 *
 * @package DhyanSoftware\Returns
 * @version 1.1.0
 *
 * @var WC_Order|null        $order              Order.
 * @var string               $email_heading      Heading.
 * @var string               $additional_content Additional content (email settings).
 * @var WC_Email             $email              Email.
 * @var array<string, mixed> $view               request_number, order_number, resolution, status, type (request type; since 1.1.0), items, link,
 *                                               message, instructions (merchant HTML), address,
 *                                               no_return (set instead of instructions and address
 *                                               when no item has to be sent back), label (bool: the
 *                                               store attached a return label or instructions file;
 *                                               since 1.1.0).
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

echo esc_html( sprintf( Wording::intro( 'customer-request-approved', (string) ( $view['type'] ?? '' ) ), (string) $view['request_number'], (string) $view['order_number'] ) ) . "\n\n";

if ( '' !== (string) ( $view['message'] ?? '' ) ) {
	echo esc_html__( 'Message from the store:', 'dhyan-returns' ) . "\n" . esc_html( (string) $view['message'] ) . "\n\n";
}

Emails::part(
	'plain/parts/request-items.php',
	array(
		'items'         => $view['items'] ?? array(),
		'with_comments' => false,
	)
);

if ( '' !== (string) ( $view['no_return'] ?? '' ) ) {
	echo esc_html( (string) $view['no_return'] ) . "\n\n";
}

if ( '' !== (string) ( $view['instructions'] ?? '' ) ) {
	echo esc_html__( 'How to return your items:', 'dhyan-returns' ) . "\n" . esc_html( trim( wp_strip_all_tags( (string) $view['instructions'] ) ) ) . "\n\n";
}

if ( '' !== (string) ( $view['address'] ?? '' ) ) {
	echo esc_html__( 'Return address:', 'dhyan-returns' ) . "\n" . esc_html( (string) $view['address'] ) . "\n\n";
}

if ( ! empty( $view['label'] ) ) {
	echo esc_html__( 'A return label or instructions file is ready for you. Download it from your return request page (link below).', 'dhyan-returns' ) . "\n\n";
}

Emails::part(
	'plain/parts/footer.php',
	array(
		'link'               => (string) ( $view['link'] ?? '' ),
		'link_text'          => __( 'View your return request:', 'dhyan-returns' ),
		'additional_content' => $additional_content,
	)
);
