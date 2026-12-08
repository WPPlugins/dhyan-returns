<?php
/**
 * The real random source.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Access;

defined( 'ABSPATH' ) || exit;

/**
 * Random bytes from the operating system's CSPRNG (random_bytes()).
 */
final class SystemRandom implements RandomSource {

	/**
	 * Random bytes.
	 *
	 * @param int $length Number of bytes (at least 1).
	 * @throws \InvalidArgumentException When the length is below 1.
	 */
	public function bytes( int $length ): string {
		if ( $length < 1 ) {
			throw new \InvalidArgumentException( 'Length must be at least 1.' );
		}

		return random_bytes( $length );
	}
}
