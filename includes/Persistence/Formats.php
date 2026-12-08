<?php
/**
 * Placeholder formats for $wpdb->insert() and $wpdb->update().
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Persistence;

defined( 'ABSPATH' ) || exit;

/**
 * Maps row values to `%d` / `%s` so every value is bound by $wpdb->prepare().
 */
final class Formats {

	/**
	 * Formats for a row: `%d` for integers, `%s` for everything else.
	 * NULL values are written as SQL NULL by $wpdb whatever the format.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return string[]
	 */
	public static function for_row( array $row ): array {
		$formats = array();
		foreach ( $row as $value ) {
			$formats[] = is_int( $value ) ? '%d' : '%s';
		}

		return $formats;
	}
}
