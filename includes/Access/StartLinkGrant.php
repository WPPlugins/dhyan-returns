<?php
/**
 * A start-a-return link token.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Access;

defined( 'ABSPATH' ) || exit;

/**
 * Start-a-return token for the Completed-order email (M7): valid until the
 * end of the return window and usable more than once until then.
 */
final class StartLinkGrant extends Grant {
}
