<?php
/**
 * What a customer is told about sending items back.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Requests;

use DhyanSoftware\Returns\Domain\RequestType;
use DhyanSoftware\Returns\Domain\ReturnRequest;
use DhyanSoftware\Returns\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * One rule for the "request approved" email (HTML and plain text) and the
 * customer's request page: the store's return instructions and return
 * address are shown only for request types whose items come back
 * (`RequestType::expects_physical_return()`: a policy return, and a
 * withdrawal, which may involve a physical return). A `refund_only` request
 * gets a "nothing to send back" line instead.
 *
 * The returns portal creates policy returns only, so a `refund_only`
 * request comes from another code path (an add-on, an import, a
 * developer). The rule is kept correct for it anyway.
 *
 * When the text is shown (which status) stays with the caller: the email is
 * the approval itself, the request page shows it while the request is
 * approved.
 */
final class ReturnInstructions {

	/**
	 * Whether the customer has to send the items of this request back.
	 *
	 * @param ReturnRequest $request Request.
	 */
	public static function needs_items_back( ReturnRequest $request ): bool {
		$needs = RequestType::expects_physical_return( $request->get_type() );

		/**
		 * Filters whether the customer has to send the items of a request back.
		 *
		 * The default follows the request type (a refund-only request: no).
		 * Every place that shows the return instructions and address (the
		 * approved email, the customer's request page) follows the result;
		 * "false" shows "You do not need to send anything back." instead. A
		 * value that is not a boolean is ignored.
		 *
		 * @since 1.1.0
		 *
		 * @param bool   $needs      Whether items come back.
		 * @param int    $request_id Request ID.
		 * @param string $type       Request type (`return`, `withdrawal` or `refund_only`).
		 */
		return self::bool_or( apply_filters( 'dhyan_returns_needs_items_back', $needs, $request->get_id(), $request->get_type() ), $needs );
	}

	/**
	 * A filtered value when it is a boolean, else the original.
	 *
	 * @param mixed $filtered Filtered value (any type a callback returned).
	 * @param bool  $original Original value.
	 */
	private static function bool_or( $filtered, bool $original ): bool {
		return is_bool( $filtered ) ? $filtered : $original;
	}

	/**
	 * Texts for the customer.
	 *
	 * @param ReturnRequest $request  Request.
	 * @param Settings      $settings Settings.
	 * @return array{instructions: string, address: string, no_return: string} Merchant HTML instructions (not yet
	 *         filtered: escape with `wp_kses_post()`), plain-text address, and the "nothing to send back" line;
	 *         instructions and address are '' when no item comes back, no_return is '' when items come back.
	 */
	public static function for_request( ReturnRequest $request, Settings $settings ): array {
		if ( ! self::needs_items_back( $request ) ) {
			return array(
				'instructions' => '',
				'address'      => '',
				'no_return'    => __( 'You do not need to send anything back.', 'dhyan-returns' ),
			);
		}

		return array(
			'instructions' => $settings->get_return_instructions(),
			'address'      => $settings->get_return_address(),
			'no_return'    => '',
		);
	}

	/**
	 * The same texts empty (nothing to show).
	 *
	 * @return array{instructions: string, address: string, no_return: string}
	 */
	public static function none(): array {
		return array(
			'instructions' => '',
			'address'      => '',
			'no_return'    => '',
		);
	}
}
