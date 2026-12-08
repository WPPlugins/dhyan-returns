<?php
/**
 * Source of the current time.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Access;

use DateTimeImmutable;

defined( 'ABSPATH' ) || exit;

/**
 * The current time, behind an interface so token lifetimes and rate-limit
 * windows can be unit-tested with a fixed clock.
 */
interface Clock {

	/**
	 * The current time in UTC.
	 */
	public function now(): DateTimeImmutable;
}
