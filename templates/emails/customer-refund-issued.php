<?php
/**
 * Customer email: refund issued (HTML).
 *
 * Override: yourtheme/woocommerce/dhyan-returns/emails/customer-refund-issued.php
 *
 * @package DhyanSoftware\Returns
 * @version 1.1.0
 *
 * @var WC_Order|null        $order              Order.
 * @var string               $email_heading      Heading.
 * @var string               $additional_content Additional content (email settings).
 * @var bool                 $sent_to_admin      Whether the email goes to the store.
 * @var bool                 $plain_text         Plain text.
 * @var WC_Email             $email              Email.
 * @var array<string, mixed> $view               request_number, order_number, resolution, status, type (request type; since 1.1.0), items, link,
 *                                               amount (formatted, plain text), gateway (bool: refunded through the payment method).
 */

declare( strict_types=1 );

use DhyanSoftware\Returns\Email\Emails;
use DhyanSoftware\Returns\Email\Wording;

defined( 'ABSPATH' ) || exit;

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's email header.
do_action( 'woocommerce_email_header', $email_heading, $email );

Emails::part( 'parts/greeting.php', array( 'order' => $order ) );
?>
<p>
	<?php
	printf(
		esc_html( Wording::intro( 'customer-refund-issued', (string) ( $view['type'] ?? '' ) ) ),
		'<strong>' . esc_html( (string) $view['amount'] ) . '</strong>',
		esc_html( (string) $view['request_number'] ),
		esc_html( (string) $view['order_number'] )
	);
	?>
</p>
<p>
	<?php
	if ( ! empty( $view['gateway'] ) ) {
		esc_html_e( 'The money has been refunded to your original payment method. Depending on your bank, it can take a few days to show.', 'dhyan-returns' );
	} else {
		esc_html_e( 'The refund is recorded; the store will pay you back outside the online payment.', 'dhyan-returns' );
	}
	?>
</p>
<?php
Emails::part(
	'parts/request-items.php',
	array(
		'items'         => $view['items'] ?? array(),
		'with_comments' => false,
	)
);
Emails::part(
	'parts/footer.php',
	array(
		'link'               => (string) ( $view['link'] ?? '' ),
		'link_text'          => __( 'View your return request', 'dhyan-returns' ),
		'additional_content' => $additional_content,
		'email'              => $email,
	)
);
