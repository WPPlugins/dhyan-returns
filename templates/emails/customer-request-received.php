<?php
/**
 * Customer email: return request received (HTML).
 *
 * Override: yourtheme/woocommerce/dhyan-returns/emails/customer-request-received.php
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
 * @var array<string, mixed> $view               request_number, order_number, resolution, status, items, link.
 */

declare( strict_types=1 );

use DhyanSoftware\Returns\Email\Emails;

defined( 'ABSPATH' ) || exit;

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's email header.
do_action( 'woocommerce_email_header', $email_heading, $email );

Emails::part( 'parts/greeting.php', array( 'order' => $order ) );
?>
<p>
	<?php
	printf(
		/* translators: 1: return request number, 2: order number. */
		esc_html__( 'We received your return request %1$s for order #%2$s. We will review it and email you when we have decided.', 'dhyan-returns' ),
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
