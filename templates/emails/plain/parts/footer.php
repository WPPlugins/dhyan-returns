<?php
/**
 * Email part: link, additional content and footer text (plain text).
 *
 * Override: yourtheme/woocommerce/dhyan-returns/emails/plain/parts/footer.php
 *
 * @package DhyanSoftware\Returns
 * @version 1.0.0
 *
 * @var string $link               URL to show ('' for none).
 * @var string $link_text          Text before the URL.
 * @var string $additional_content Additional content (email settings).
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

if ( '' !== $link ) {
	// WooCommerce turns esc_url()'s "&#038;" back into "&" when it builds the plain-text message (WC_Email::$plain_search).
	echo esc_html( $link_text ) . "\n" . esc_url( $link ) . "\n\n";
}

echo "----------------------------------------\n\n";

if ( $additional_content ) {
	echo esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) );
	echo "\n\n----------------------------------------\n\n";
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's email footer text.
echo wp_kses_post( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) );
