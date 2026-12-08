<?php
/**
 * A guest access link token.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Access;

defined( 'ABSPATH' ) || exit;

/**
 * Single-use guest access token (60 minutes) for an order, to be emailed to
 * the order's billing address by the portal (M5).
 */
final class AccessGrant extends Grant {
}
