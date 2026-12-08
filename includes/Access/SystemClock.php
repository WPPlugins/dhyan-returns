<?php
/**
 * The real clock.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Access;

use DateTimeImmutable;
use DhyanSoftware\Returns\Domain\RowFormat;

defined( 'ABSPATH' ) || exit;

/**
 * The current UTC time, truncated to whole seconds (the precision of the
 * database columns the expiry times are stored in).
 */
final class SystemClock implements Clock {

	/**
	 * The current time in UTC.
	 */
	public function now(): DateTimeImmutable {
		return RowFormat::now();
	}
}
