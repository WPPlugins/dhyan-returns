<?php
/**
 * Email part: the items of a return request (plain text).
 *
 * Override: yourtheme/woocommerce/dhyan-returns/emails/plain/parts/request-items.php
 *
 * @package DhyanSoftware\Returns
 * @version 1.1.0
 *
 * @var array<int, array{name: string, qty: int, reason: string, comment: string}> $items         Lines.
 * @var bool                                                                       $with_comments Show the customer's comments (store email).
 * @var int                                                                        $request_id    Request ID (0 in previews; since 1.1.0).
 * @var string                                                                     $email_id      WooCommerce email ID, for example dhyan_returns_customer_request_approved (since 1.1.0).
 * @var bool                                                                       $plain_text    Whether this is the plain-text part (since 1.1.0).
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

foreach ( $items as $dhyan_returns_item ) {
	echo esc_html(
		sprintf(
			/* translators: 1: product name, 2: quantity, 3: return reason. */
			__( '- %1$s × %2$d (%3$s)', 'dhyan-returns' ),
			wp_strip_all_tags( (string) $dhyan_returns_item['name'] ),
			(int) $dhyan_returns_item['qty'],
			wp_strip_all_tags( (string) $dhyan_returns_item['reason'] )
		)
	) . "\n";

	if ( $with_comments && '' !== (string) $dhyan_returns_item['comment'] ) {
		/* translators: %s: the customer's comment. */
		echo esc_html( sprintf( __( '  Customer comment: %s', 'dhyan-returns' ), wp_strip_all_tags( (string) $dhyan_returns_item['comment'] ) ) ) . "\n";
	}
}

echo "\n";

/**
 * Fires in the plugin's emails after the items of the request.
 *
 * Print HTML or plain text to match `$plain_text`; the callback escapes its
 * own output. Not fired in email previews.
 *
 * @since 1.1.0
 *
 * @param int    $request_id Request ID.
 * @param string $email_id   WooCommerce email ID.
 * @param bool   $plain_text Whether this is the plain-text part.
 */
if ( $request_id > 0 ) {
	do_action( 'dhyan_returns_email_request_details', $request_id, $email_id, $plain_text );
}
