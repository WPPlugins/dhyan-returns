<?php
/**
 * Customer email: return request rejected, with the reason (HTML).
 *
 * Override: yourtheme/woocommerce/dhyan-returns/emails/customer-request-rejected.php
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
 * @var array<string, mixed> $view               request_number, order_number, resolution, status, type (request type; since 1.1.0), items, link, reason (plain text).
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
		esc_html( Wording::intro( 'customer-request-rejected', (string) ( $view['type'] ?? '' ) ) ),
		esc_html( (string) $view['request_number'] ),
		esc_html( (string) $view['order_number'] )
	);
	?>
</p>
<?php if ( '' !== (string) ( $view['reason'] ?? '' ) ) : ?>
	<h2><?php esc_html_e( 'Reason', 'dhyan-returns' ); ?></h2>
	<p style="white-space: pre-wrap;"><?php echo esc_html( (string) $view['reason'] ); ?></p>
<?php endif; ?>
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
