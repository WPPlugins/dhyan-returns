<?php
/**
 * Bulk removal of the plugin's options.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Persistence;

defined( 'ABSPATH' ) || exit;

/**
 * Deletes every option whose name starts with the plugin's prefix (uninstall
 * with the opt-in only), so an option added by a newer version cannot be
 * forgotten.
 */
final class Options {

	/** Option names read per query (a memory bound only: batches repeat until none is left). */
	public const BATCH = 500;

	/**
	 * Delete every option of the current site whose name starts with a
	 * prefix, in batches of BATCH names until none is left (or a batch
	 * removes nothing). Transient rows (`_transient_…`) do not start with the
	 * prefix and are left to Transients::delete_with_prefix().
	 *
	 * @param string $prefix Option name prefix; must start with `dhyan_returns_`.
	 * @return int Number of options deleted.
	 * @throws \InvalidArgumentException When the prefix is not one of the plugin's.
	 */
	public static function delete_with_prefix( string $prefix ): int {
		global $wpdb;

		if ( 1 !== preg_match( '/^dhyan_returns_[a-z0-9_]*\z/', $prefix ) ) {
			throw new \InvalidArgumentException( 'Only the plugin\'s own options can be deleted.' );
		}

		$deleted = 0;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Names are listed so each can go through delete_option() (caches and hooks).
			$names = $wpdb->get_col(
				$wpdb->prepare(
					'SELECT option_name FROM %i WHERE option_name LIKE %s ORDER BY option_name LIMIT %d',
					$wpdb->options,
					$wpdb->esc_like( $prefix ) . '%',
					self::BATCH
				)
			);
			$names = is_array( $names ) ? $names : array();
			$found = count( $names );

			$batch = 0;
			foreach ( $names as $name ) {
				if ( is_string( $name ) && delete_option( $name ) ) {
					++$batch;
				}
			}
			$deleted += $batch;
		} while ( self::BATCH === $found && $batch > 0 );

		return $deleted;
	}
}
