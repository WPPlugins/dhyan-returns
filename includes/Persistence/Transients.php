<?php
/**
 * Bulk removal of the plugin's transients.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Persistence;

defined( 'ABSPATH' ) || exit;

/**
 * Deletes transients whose names are hashes (the rate-limit counters), which
 * cannot be listed by name through the Transients API.
 */
final class Transients {

	/**
	 * Delete every transient (and its timeout) whose name starts with a prefix.
	 *
	 * Works on transients stored in the options table. With a persistent object
	 * cache transients live in the cache instead and expire on their own (the
	 * rate-limit counters within an hour).
	 *
	 * @param string $prefix Transient name prefix; must start with `dhyan_returns_` (that alone = every transient of the plugin, M11).
	 * @return int Number of option rows deleted.
	 * @throws \InvalidArgumentException When the prefix is not one of the plugin's.
	 */
	public static function delete_with_prefix( string $prefix ): int {
		global $wpdb;

		if ( 1 !== preg_match( '/^dhyan_returns_[a-z0-9_]*\z/', $prefix ) ) {
			throw new \InvalidArgumentException( 'Only the plugin\'s own transients can be deleted.' );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Hashed transient names cannot be deleted one by one through the Transients API; caches are cleared below.
		$deleted = $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s',
				$wpdb->options,
				$wpdb->esc_like( '_transient_' . $prefix ) . '%',
				$wpdb->esc_like( '_transient_timeout_' . $prefix ) . '%'
			)
		);

		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );

		return is_int( $deleted ) ? $deleted : 0;
	}
}
