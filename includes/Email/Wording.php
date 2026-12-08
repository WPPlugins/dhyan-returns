<?php
/**
 * Subject, heading and intro of the customer emails, by request type.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Email;

use DhyanSoftware\Returns\Domain\RequestType;

defined( 'ABSPATH' ) || exit;

/**
 * A `withdrawal` request (statutory, recorded from WooCommerce's order
 * withdrawal, M10) is not a request under the store's return policy, so the
 * six customer emails a withdrawal can get (approved, rejected, refund
 * issued, store credit, completed, cancelled) do not call it a "return
 * request" in their subject, heading and first sentence (M18 part 2).
 *
 * - `return` and `refund_only` requests keep the 1.0 wording, word for word.
 * - The withdrawal wording is neutral and was approved 2026-12-02. It states what happened, nothing about rights or deadlines.
 * - The merchant edits the withdrawal subject and heading on WooCommerce →
 *   Settings → Emails (fields SUBJECT_FIELD and HEADING_FIELD of each email);
 *   an empty field uses the merchant's own saved subject / heading, and only
 *   a store that never changed them gets the defaults below (`pick()`). The intro sentence lives in the
 *   templates (theme overrides).
 * - The "received" email is not sent for a withdrawal (`Triggers`), and the
 *   access link and the store's email are not about one request type.
 *
 * Pure: no WordPress function other than `__()`.
 */
final class Wording {

	/**
	 * Email settings field: the subject used for a withdrawal.
	 */
	public const SUBJECT_FIELD = 'subject_withdrawal';

	/**
	 * Email settings field: the heading used for a withdrawal.
	 */
	public const HEADING_FIELD = 'heading_withdrawal';

	/**
	 * Template slugs of the emails with withdrawal wording.
	 */
	public const TYPE_AWARE = array(
		'customer-request-approved',
		'customer-request-rejected',
		'customer-refund-issued',
		'customer-store-credit',
		'customer-request-completed',
		'customer-request-cancelled',
	);

	/**
	 * Whether an email has withdrawal wording.
	 *
	 * @param string $slug Template slug.
	 */
	public static function is_type_aware( string $slug ): bool {
		return in_array( $slug, self::TYPE_AWARE, true );
	}

	/**
	 * Whether an email about a request of this type uses the withdrawal wording.
	 *
	 * @param string $slug Template slug.
	 * @param string $type Request type.
	 */
	public static function uses_withdrawal_wording( string $slug, string $type ): bool {
		return RequestType::WITHDRAWAL === $type && self::is_type_aware( $slug );
	}

	/**
	 * The subject (or heading) of a withdrawal send: the withdrawal field when
	 * the merchant filled it in; otherwise the merchant's own saved subject
	 * (or heading), so a store that customised its emails (often in its own
	 * language) keeps its text; otherwise the withdrawal default. Values are
	 * compared trimmed; the chosen one is returned as stored.
	 *
	 * @param string $withdrawal Saved withdrawal field ('' when empty).
	 * @param string $saved      Saved normal subject or heading ('' when the merchant never changed it).
	 * @param string $fallback   Withdrawal default.
	 */
	public static function pick( string $withdrawal, string $saved, string $fallback ): string {
		if ( '' !== trim( $withdrawal ) ) {
			return $withdrawal;
		}

		return '' !== trim( $saved ) ? $saved : $fallback;
	}

	/**
	 * Default subject for a withdrawal ('' for an email without withdrawal wording).
	 * Approved 2026-12-02.
	 *
	 * @param string $slug Template slug.
	 */
	public static function withdrawal_subject( string $slug ): string {
		switch ( $slug ) {
			case 'customer-request-approved':
				return __( 'Your withdrawal {request_number}: next steps', 'dhyan-returns' );
			case 'customer-request-rejected':
				return __( 'Update on your withdrawal {request_number}', 'dhyan-returns' );
			case 'customer-refund-issued':
				return __( 'Your refund for withdrawal {request_number}', 'dhyan-returns' );
			case 'customer-store-credit':
				return __( 'Your store credit for withdrawal {request_number}', 'dhyan-returns' );
			case 'customer-request-completed':
				return __( 'Your withdrawal {request_number} is complete', 'dhyan-returns' );
			case 'customer-request-cancelled':
				return __( 'Your withdrawal {request_number} was cancelled', 'dhyan-returns' );
		}

		return '';
	}

	/**
	 * Default heading for a withdrawal ('' for an email without withdrawal wording).
	 * Approved 2026-12-02.
	 *
	 * @param string $slug Template slug.
	 */
	public static function withdrawal_heading( string $slug ): string {
		switch ( $slug ) {
			case 'customer-request-approved':
				return __( 'Withdrawal: next steps', 'dhyan-returns' );
			case 'customer-request-rejected':
				return __( 'Update on your withdrawal', 'dhyan-returns' );
			case 'customer-refund-issued':
				return __( 'Refund issued', 'dhyan-returns' );
			case 'customer-store-credit':
				return __( 'Your store credit', 'dhyan-returns' );
			case 'customer-request-completed':
				return __( 'Withdrawal complete', 'dhyan-returns' );
			case 'customer-request-cancelled':
				return __( 'Withdrawal cancelled', 'dhyan-returns' );
		}

		return '';
	}

	/**
	 * The first sentence of an email, as a format for `sprintf()` (not
	 * escaped). The arguments are the same for both wordings:
	 *
	 * - approved, rejected, completed, cancelled: 1 request number, 2 order number;
	 * - refund issued, store credit: 1 amount, 2 request number, 3 order number.
	 *
	 * Return wording = 1.0. Withdrawal wording: approved 2026-12-02.
	 *
	 * @param string $slug     Template slug.
	 * @param string $type     Request type.
	 * @param bool   $exchange Completed email: the request was an exchange.
	 */
	public static function intro( string $slug, string $type, bool $exchange = false ): string {
		return self::uses_withdrawal_wording( $slug, $type ) ? self::withdrawal_intro( $slug, $exchange ) : self::return_intro( $slug, $exchange );
	}

	/**
	 * The 1.0 first sentences.
	 *
	 * @param string $slug     Template slug.
	 * @param bool   $exchange Completed email: an exchange.
	 */
	private static function return_intro( string $slug, bool $exchange ): string {
		switch ( $slug ) {
			case 'customer-request-approved':
				/* translators: 1: return request number, 2: order number. */
				return __( 'Good news: your return request %1$s for order #%2$s is approved.', 'dhyan-returns' );
			case 'customer-request-rejected':
				/* translators: 1: return request number, 2: order number. */
				return __( 'We are sorry: we could not approve your return request %1$s for order #%2$s.', 'dhyan-returns' );
			case 'customer-refund-issued':
				/* translators: 1: refunded amount, 2: return request number, 3: order number. */
				return __( 'We have refunded %1$s for your return request %2$s (order #%3$s).', 'dhyan-returns' );
			case 'customer-store-credit':
				/* translators: 1: store credit amount, 2: return request number, 3: order number. */
				return __( 'Your store credit of %1$s for return request %2$s (order #%3$s) is ready.', 'dhyan-returns' );
			case 'customer-request-completed':
				return $exchange
					/* translators: 1: return request number, 2: order number. */
					? __( 'Your exchange for return request %1$s (order #%2$s) is complete.', 'dhyan-returns' )
					/* translators: 1: return request number, 2: order number. */
					: __( 'Your return request %1$s (order #%2$s) is complete.', 'dhyan-returns' );
			case 'customer-request-cancelled':
				/* translators: 1: return request number, 2: order number. */
				return __( 'Your return request %1$s for order #%2$s has been cancelled. Nothing else will happen with it.', 'dhyan-returns' );
		}

		return '';
	}

	/**
	 * The withdrawal first sentences (approved 2026-12-02).
	 *
	 * @param string $slug     Template slug.
	 * @param bool   $exchange Completed email: an exchange.
	 */
	private static function withdrawal_intro( string $slug, bool $exchange ): string {
		switch ( $slug ) {
			case 'customer-request-approved':
				/* translators: 1: withdrawal request number, 2: order number. */
				return __( 'We have processed your withdrawal %1$s for order #%2$s. The next steps are below.', 'dhyan-returns' );
			case 'customer-request-rejected':
				/* translators: 1: withdrawal request number, 2: order number. */
				return __( 'We could not process your withdrawal %1$s for order #%2$s. The store\'s explanation is below.', 'dhyan-returns' );
			case 'customer-refund-issued':
				/* translators: 1: refunded amount, 2: withdrawal request number, 3: order number. */
				return __( 'We have refunded %1$s for your withdrawal %2$s (order #%3$s).', 'dhyan-returns' );
			case 'customer-store-credit':
				/* translators: 1: store credit amount, 2: withdrawal request number, 3: order number. */
				return __( 'Your store credit of %1$s for withdrawal %2$s (order #%3$s) is ready.', 'dhyan-returns' );
			case 'customer-request-completed':
				return $exchange
					/* translators: 1: withdrawal request number, 2: order number. */
					? __( 'The exchange for your withdrawal %1$s (order #%2$s) is complete.', 'dhyan-returns' )
					/* translators: 1: withdrawal request number, 2: order number. */
					: __( 'Your withdrawal %1$s (order #%2$s) is complete.', 'dhyan-returns' );
			case 'customer-request-cancelled':
				/* translators: 1: withdrawal request number, 2: order number. */
				return __( 'Your withdrawal %1$s for order #%2$s has been cancelled in our records. If you did not expect this, please contact us.', 'dhyan-returns' );
		}

		return '';
	}
}
