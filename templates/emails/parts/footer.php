<?php
/**
 * Email part: link, additional content and WooCommerce's footer (HTML).
 *
 * Override: yourtheme/woocommerce/dhyan-returns/emails/parts/footer.php
 *
 * @package DhyanSoftware\Returns
 * @version 1.0.0
 *
 * @var string   $link               URL to show ('' for none).
 * @var string   $link_text          Link text.
 * @var string   $additional_content Additional content (email settings).
 * @var WC_Email $email              Email.
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;
?>
<?php if ( '' !== $link ) : ?>
	<p><a class="link" href="<?php echo esc_url( $link ); ?>"><?php echo esc_html( $link_text ); ?></a></p>
<?php endif; ?>
<?php
if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's email footer.
do_action( 'woocommerce_email_footer', $email );
