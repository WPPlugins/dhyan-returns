<?php
/**
 * A new guest session.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Access;

defined( 'ABSPATH' ) || exit;

/**
 * Opaque guest session ID (fixed 30-minute lifetime) for the session cookie.
 * The ID is random, never the order number or ID.
 */
final class GuestSessionGrant extends Grant {
}
