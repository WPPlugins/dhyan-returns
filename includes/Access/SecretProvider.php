<?php
/**
 * Source of the per-site secret.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Access;

defined( 'ABSPATH' ) || exit;

/**
 * The per-site HMAC key used for email hashes and rate-limit keys.
 */
interface SecretProvider {

	/**
	 * The secret: 64 lowercase hex characters (32 random bytes).
	 */
	public function get(): string;
}
