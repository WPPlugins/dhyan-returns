<?php
/**
 * Source of random bytes.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Access;

defined( 'ABSPATH' ) || exit;

/**
 * Cryptographically secure random bytes, behind an interface so unit tests
 * can be deterministic.
 */
interface RandomSource {

	/**
	 * Random bytes.
	 *
	 * @param int $length Number of bytes (at least 1).
	 */
	public function bytes( int $length ): string;
}
