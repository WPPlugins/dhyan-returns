<?php
/**
 * Customer email: store credit issued, with the coupon code (plain text).
 *
 * Override: yourtheme/woocommerce/dhyan-returns/emails/plain/customer-store-credit.php
 *
 * The coupon code is not in $view: read it with $email->get_coupon_code()
 * (letters, digits, "-" and "_" only, checked by the email class) and print
 * it with esc_html().
 *
 * @package DhyanSoftware\Returns
 * @version 1.1.0
 *
 * @var WC_Order|null                                   $order              Order.
 * @var string                                          $email_heading      Heading.
 * @var string                                          $additional_content Additional content (email settings).
 * @var DhyanSoftware\Returns\Email\CustomerStoreCredit $email              Email.
 * @var array<string, mixed>                            $view               request_number, order_number, resolution, status, type (request type; since 1.1.0), link, amount, expires.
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

echo esc_html( sprintf( Wording::intro( 'customer-store-credit', (string) ( $view['type'] ?? '' ) ), (string) $view['amount'], (string) $view['request_number'], (string) $view['order_number'] ) ) . "\n\n";

echo esc_html__( 'Your coupon code:', 'dhyan-returns' ) . ' ' . esc_html( $email->get_coupon_code() ) . "\n";

if ( '' !== (string) ( $view['expires'] ?? '' ) ) {
	/* translators: %s: expiry date. */
	echo esc_html( sprintf( __( 'Valid until %s.', 'dhyan-returns' ), (string) $view['expires'] ) ) . "\n";
} else {
	echo esc_html__( 'No expiry.', 'dhyan-returns' ) . "\n";
}

echo esc_html__( 'Enter the code at checkout. It can be used once, with your billing email address.', 'dhyan-returns' ) . "\n\n";

Emails::part(
	'plain/parts/footer.php',
	array(
		'link'               => (string) ( $view['link'] ?? '' ),
		'link_text'          => __( 'View your return request:', 'dhyan-returns' ),
		'additional_content' => $additional_content,
	)
);
