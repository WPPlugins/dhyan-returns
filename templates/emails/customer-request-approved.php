<?php
/**
 * Customer email: return request approved, with the return instructions (HTML).
 *
 * Override: yourtheme/woocommerce/dhyan-returns/emails/customer-request-approved.php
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
 *                                               message (plain text), instructions (merchant HTML), address (plain text),
 *                                               no_return (plain text: set instead of instructions and
 *                                               address when no item has to be sent back), label (bool: the store
 *                                               attached a return label or instructions file; since 1.1.0).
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
		esc_html( Wording::intro( 'customer-request-approved', (string) ( $view['type'] ?? '' ) ) ),
		esc_html( (string) $view['request_number'] ),
		esc_html( (string) $view['order_number'] )
	);
	?>
</p>
<?php if ( '' !== (string) ( $view['message'] ?? '' ) ) : ?>
	<h2><?php esc_html_e( 'Message from the store', 'dhyan-returns' ); ?></h2>
	<p style="white-space: pre-wrap;"><?php echo esc_html( (string) $view['message'] ); ?></p>
<?php endif; ?>
<?php
Emails::part(
	'parts/request-items.php',
	array(
		'items'         => $view['items'] ?? array(),
		'with_comments' => false,
	)
);
?>
<?php if ( '' !== (string) ( $view['no_return'] ?? '' ) ) : ?>
	<p><?php echo esc_html( (string) $view['no_return'] ); ?></p>
<?php endif; ?>
<?php if ( '' !== (string) ( $view['instructions'] ?? '' ) ) : ?>
	<h2><?php esc_html_e( 'How to return your items', 'dhyan-returns' ); ?></h2>
	<div class="dhyan-returns-instructions"><?php echo wp_kses_post( (string) $view['instructions'] ); ?></div>
<?php endif; ?>
<?php if ( '' !== (string) ( $view['address'] ?? '' ) ) : ?>
	<h2><?php esc_html_e( 'Return address', 'dhyan-returns' ); ?></h2>
	<p style="white-space: pre-line;"><?php echo esc_html( (string) $view['address'] ); ?></p>
<?php endif; ?>
<?php if ( ! empty( $view['label'] ) ) : ?>
	<p><?php esc_html_e( 'A return label or instructions file is ready for you. Download it from your return request page (link below).', 'dhyan-returns' ); ?></p>
<?php endif; ?>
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
