<?php
/**
 * Store email: new return request (HTML).
 *
 * Override: yourtheme/woocommerce/dhyan-returns/emails/new-request.php
 *
 * No billing address, phone or customer email: the order screen has them.
 *
 * @package DhyanSoftware\Returns
 * @version 1.0.0
 *
 * @var WC_Order|null        $order              Order.
 * @var string               $email_heading      Heading.
 * @var string               $additional_content Additional content (email settings).
 * @var bool                 $sent_to_admin      Whether the email goes to the store.
 * @var bool                 $plain_text         Plain text.
 * @var WC_Email             $email              Email.
 * @var array<string, mixed> $view               request_number, order_number, resolution, status, items (with comments),
 *                                               order_url, guest (bool).
 */

declare( strict_types=1 );

use DhyanSoftware\Returns\Email\Emails;

defined( 'ABSPATH' ) || exit;

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's email header.
do_action( 'woocommerce_email_header', $email_heading, $email );
?>
<p>
	<?php
	printf(
		/* translators: 1: return request number, 2: order number. */
		esc_html__( 'A customer submitted return request %1$s for order #%2$s.', 'dhyan-returns' ),
		esc_html( (string) $view['request_number'] ),
		esc_html( (string) $view['order_number'] )
	);
	?>
</p>
<p>
	<?php
	/* translators: %s: requested outcome, for example "Refund". */
	printf( esc_html__( 'Requested outcome: %s', 'dhyan-returns' ), esc_html( (string) $view['resolution'] ) );
	?>
	<br />
	<?php
	if ( ! empty( $view['guest'] ) ) {
		esc_html_e( 'Submitted as a guest (verified by the billing email).', 'dhyan-returns' );
	} else {
		esc_html_e( 'Submitted from the customer\'s account.', 'dhyan-returns' );
	}
	?>
</p>
<?php
Emails::part(
	'parts/request-items.php',
	array(
		'items'         => $view['items'] ?? array(),
		'with_comments' => true,
	)
);
Emails::part(
	'parts/footer.php',
	array(
		'link'               => (string) ( $view['order_url'] ?? '' ),
		'link_text'          => __( 'Open the order', 'dhyan-returns' ),
		'additional_content' => $additional_content,
		'email'              => $email,
	)
);
