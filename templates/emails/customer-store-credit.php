<?php
/**
 * Customer email: store credit issued, with the coupon code (HTML).
 *
 * Override: yourtheme/woocommerce/dhyan-returns/emails/customer-store-credit.php
 *
 * The coupon code is not in $view: read it with $email->get_coupon_code()
 * (letters, digits, "-" and "_" only, checked by the email class) and print
 * it with esc_html().
 *
 * @package DhyanSoftware\Returns
 * @version 1.1.0
 *
 * @var WC_Order|null                                       $order              Order.
 * @var string                                              $email_heading      Heading.
 * @var string                                              $additional_content Additional content (email settings).
 * @var bool                                                $sent_to_admin      Whether the email goes to the store.
 * @var bool                                                $plain_text         Plain text.
 * @var DhyanSoftware\Returns\Email\CustomerStoreCredit     $email              Email.
 * @var array<string, mixed>                                $view               request_number, order_number, resolution, status, type (request type; since 1.1.0), link,
 *                                                                              amount (formatted, plain text), expires (formatted date or '').
 */

declare( strict_types=1 );

use DhyanSoftware\Returns\Email\Emails;
use DhyanSoftware\Returns\Email\Wording;

defined( 'ABSPATH' ) || exit;

$dhyan_returns_code = $email->get_coupon_code();

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's email header.
do_action( 'woocommerce_email_header', $email_heading, $email );

Emails::part( 'parts/greeting.php', array( 'order' => $order ) );
?>
<p>
	<?php
	printf(
		esc_html( Wording::intro( 'customer-store-credit', (string) ( $view['type'] ?? '' ) ) ),
		'<strong>' . esc_html( (string) $view['amount'] ) . '</strong>',
		esc_html( (string) $view['request_number'] ),
		esc_html( (string) $view['order_number'] )
	);
	?>
</p>
<h2><?php esc_html_e( 'Your coupon code', 'dhyan-returns' ); ?></h2>
<p style="font-size: 20px; font-weight: bold; letter-spacing: 1px;"><code><?php echo esc_html( $dhyan_returns_code ); ?></code></p>
<p>
	<?php
	if ( '' !== (string) ( $view['expires'] ?? '' ) ) {
		/* translators: %s: expiry date. */
		printf( esc_html__( 'Valid until %s.', 'dhyan-returns' ), esc_html( (string) $view['expires'] ) );
	} else {
		esc_html_e( 'No expiry.', 'dhyan-returns' );
	}
	?>
</p>
<p><?php esc_html_e( 'Enter the code at checkout. It can be used once, with your billing email address.', 'dhyan-returns' ); ?></p>
<?php
Emails::part(
	'parts/footer.php',
	array(
		'link'               => (string) ( $view['link'] ?? '' ),
		'link_text'          => __( 'View your return request', 'dhyan-returns' ),
		'additional_content' => $additional_content,
		'email'              => $email,
	)
);
