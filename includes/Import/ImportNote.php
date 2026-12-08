<?php
/**
 * Text of an imported request's private note.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Import;

defined( 'ABSPATH' ) || exit;

/**
 * The private note of an imported request (M17): what the other plugin
 * recorded and the refunds the order holds, as plain text. It is stored as
 * an event body and escaped when shown, like every note.
 *
 * Amounts are listed for reference only; they are not money events of this
 * plugin (they cannot be tied to the request). Attachments are named, not
 * linked: the files stay where the other plugin keeps them. The customer's
 * bank details and the other plugin's order messages are never part of it.
 */
final class ImportNote {

	/**
	 * The note.
	 *
	 * @param ImportPlan $plan  Plan.
	 * @param string     $label Name of the source plugin.
	 */
	public static function text( ImportPlan $plan, string $label ): string {
		$facts    = $plan->facts;
		$currency = '' === $plan->currency ? '' : ' ' . $plan->currency;
		$lines    = array();

		/* translators: %s: name of the other returns plugin. */
		$lines[] = sprintf( __( 'Imported from %s. Recorded there:', 'dhyan-returns' ), $label );

		if ( '' !== $facts['amount'] ) {
			/* translators: %s: amount with currency code, for example "25.00 EUR". */
			$lines[] = sprintf( __( '- Requested amount: %s', 'dhyan-returns' ), $facts['amount'] . $currency );
		}
		if ( '' !== $facts['shipping'] && 0.0 !== (float) $facts['shipping'] ) {
			/* translators: %s: amount with currency code. */
			$lines[] = sprintf( __( '- Shipping to refund: %s', 'dhyan-returns' ), $facts['shipping'] . $currency );
		}
		/* translators: %s: refund method, for example "Manual refund". */
		$lines[] = sprintf( __( '- Refund method: %s', 'dhyan-returns' ), self::method( $facts['refund_method'] ) );
		$lines[] = $facts['refund_done'] ? __( '- Refund marked as processed: yes', 'dhyan-returns' ) : __( '- Refund marked as processed: no', 'dhyan-returns' );
		if ( $facts['keep_item'] ) {
			$lines[] = __( '- Refund without returning the item', 'dhyan-returns' );
		}

		if ( array() === $facts['refunds'] ) {
			$lines[] = __( 'Refunds on this order: none.', 'dhyan-returns' );
		} else {
			$lines[] = __( 'Refunds on this order (for reference; not recorded as refunds of this request):', 'dhyan-returns' );
			$format  = (string) get_option( 'date_format' );
			foreach ( $facts['refunds'] as $refund ) {
				$lines[] = sprintf(
					/* translators: 1: refund ID, 2: amount with currency code, 3: date. */
					__( '- Refund #%1$d: %2$s on %3$s', 'dhyan-returns' ),
					$refund['id'],
					( '' === $refund['amount'] ? '?' : $refund['amount'] ) . $currency,
					$refund['time'] > 0 ? (string) wp_date( $format, $refund['time'] ) : '?'
				);
			}
		}

		if ( array() !== $facts['attachments'] ) {
			/* translators: %s: file names, comma-separated. */
			$lines[] = sprintf( __( 'Customer attachments (kept by the other plugin, not copied): %s', 'dhyan-returns' ), implode( ', ', $facts['attachments'] ) );
		}

		foreach ( $facts['clamped'] as $item_id => $qty ) {
			/* translators: 1: order item ID, 2: quantity. */
			$lines[] = sprintf( __( 'Order item #%1$d: quantity reduced to the %2$d ordered.', 'dhyan-returns' ), $item_id, $qty );
		}
		foreach ( $facts['claimed'] as $item_id => $qty ) {
			/* translators: 1: order item ID, 2: quantity. */
			$lines[] = sprintf( __( 'Order item #%1$d: quantity reduced to %2$d; the rest is already in another return request or refunded.', 'dhyan-returns' ), $item_id, $qty );
		}
		foreach ( $facts['dropped'] as $dropped ) {
			$lines[] = sprintf(
				/* translators: 1: order item ID as stored by the other plugin, 2: why the line was not imported. */
				__( 'Line for order item #%1$s not imported: %2$s', 'dhyan-returns' ),
				'' === $dropped['item_id'] ? '?' : $dropped['item_id'],
				self::line_reason( $dropped['reason'] )
			);
		}

		return implode( "\n", $lines );
	}

	/**
	 * Label of the other plugin's refund method.
	 *
	 * @param string $method Method code.
	 */
	private static function method( string $method ): string {
		switch ( $method ) {
			case 'manual_method':
				return __( 'Manual refund', 'dhyan-returns' );
			case 'wallet_method':
			case 'terrawallet':
				return __( 'Wallet', 'dhyan-returns' );
			case '':
				return __( 'Not chosen', 'dhyan-returns' );
			default:
				return __( 'Other', 'dhyan-returns' );
		}
	}

	/**
	 * Why a line was not imported.
	 *
	 * @param string $reason Mapper::LINE_* value.
	 */
	private static function line_reason( string $reason ): string {
		switch ( $reason ) {
			case Mapper::LINE_NOT_IN_ORDER:
				return __( 'not an item of this order', 'dhyan-returns' );
			case Mapper::LINE_DUPLICATE:
				return __( 'listed twice', 'dhyan-returns' );
			case Mapper::LINE_ALREADY_REQUESTED:
				return __( 'already in another return request or refunded', 'dhyan-returns' );
			default:
				return __( 'no valid quantity', 'dhyan-returns' );
		}
	}
}
