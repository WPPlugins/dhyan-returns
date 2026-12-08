<?php
/**
 * The current visitor may not perform a request action.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Requests;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown by the request and resolution services when the current user lacks
 * the shop-management capability (merchant actions) or does not own the
 * request (customer cancel). Fixed message; nothing was written.
 */
final class AuthorizationException extends \RuntimeException {

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct( 'Not allowed.' );
	}
}
