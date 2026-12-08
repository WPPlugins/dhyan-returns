<?php
/**
 * Customer email: one-time link to the guest returns page (HTML).
 *
 * Override: yourtheme/woocommerce/dhyan-returns/emails/customer-access-link.php
 *
 * The link is not in $view: print $email->get_link() with esc_url().
 *
 * @package DhyanSoftware\Returns
 * @version 1.0.0
 *
 * @var WC_Order|null                                  $order              Order.
 * @var string                                         $email_heading      Heading.
 * @var string                                         $additional_content Additional content (email settings).
 * @var bool                                           $sent_to_admin      Whether the email goes to the store.
 * @var bool                                           $plain_text         Plain text.
 * @var DhyanSoftware\Returns\Email\CustomerAccessLink $email              Email.
 * @var array<string, mixed>                           $view               order_number.
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's email header.
do_action( 'woocommerce_email_header', $email_heading, $email );
?>
<p>
	<?php
	printf(
		/* translators: %s: order number. */
		esc_html__( 'You asked to return items from order #%s. Use the link below to see the order and choose what to return.', 'dhyan-returns' ),
		esc_html( (string) $view['order_number'] )
	);
	?>
</p>
<p><a class="link" href="<?php echo esc_url( $email->get_link() ); ?>"><?php esc_html_e( 'Start your return', 'dhyan-returns' ); ?></a></p>
<p><?php esc_html_e( 'The link works once and expires in 60 minutes. If you did not ask for it, you can ignore this email.', 'dhyan-returns' ); ?></p>
<?php
if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's email footer.
do_action( 'woocommerce_email_footer', $email );
