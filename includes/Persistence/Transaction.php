<?php
/**
 * Database transactions for multi-row writes.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Persistence;

defined( 'ABSPATH' ) || exit;

/**
 * Wraps a group of writes to the plugin's tables in one transaction, so a new
 * request, its items and its first event are stored together or not at all.
 *
 * The tables are created by dbDelta() with the server's default engine
 * (InnoDB on every supported MySQL/MariaDB version). On an engine without
 * transactions the statements are accepted and ignored, and a failure in the
 * middle could leave a request without items; see the M5 notes in
 * docs/DEVELOPMENT-LOG.md.
 */
final class Transaction {

	/**
	 * Run a callback inside a transaction: commit when it returns, roll back
	 * and rethrow when it throws.
	 *
	 * @template T
	 * @param callable(): T $callback Writes.
	 * @return T
	 * @throws \Throwable Whatever the callback threw, after the rollback.
	 */
	public static function run( callable $callback ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fixed statement without input; transactions cannot be expressed through $wpdb helpers.
		$wpdb->query( 'START TRANSACTION' );

		try {
			$result = $callback();
		} catch ( \Throwable $e ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fixed statement without input.
			$wpdb->query( 'ROLLBACK' );
			throw $e;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fixed statement without input.
		$wpdb->query( 'COMMIT' );

		return $result;
	}
}
