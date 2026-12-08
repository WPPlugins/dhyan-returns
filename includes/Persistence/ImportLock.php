<?php
/**
 * The database lock that lets one import batch run at a time.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Persistence;

defined( 'ABSPATH' ) || exit;

/**
 * One import batch at a time per site (M17), with a MySQL/MariaDB named
 * lock like OrderLock. Named locks belong to the database connection and
 * are released when it closes, so a batch that dies (a fatal error, a killed
 * process) never leaves the lock behind and no expiry time is needed.
 *
 * The name carries a short hash of the database name and the table prefix,
 * so two sites on one MySQL server, and two sites of one multisite network
 * (each has its own prefix), never wait for each other.
 *
 * An instance releases only a lock it took itself.
 */
final class ImportLock {

	/**
	 * Whether this instance holds the lock.
	 *
	 * @var bool
	 */
	private bool $held = false;

	/**
	 * Lock name of the current site (29 characters; the limit is 64).
	 */
	public static function name(): string {
		global $wpdb;

		$database = defined( 'DB_NAME' ) ? (string) DB_NAME : '';

		return 'dhyan_returns_import_' . substr( md5( $database . '|' . $wpdb->prefix ), 0, 8 );
	}

	/**
	 * Take the lock without waiting.
	 *
	 * @return bool True when this instance holds the lock.
	 */
	public function acquire(): bool {
		global $wpdb;

		if ( $this->held ) {
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock, not data: it must reach the server every time.
		$granted = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', self::name(), 0 ) );

		if ( null === $granted && function_exists( 'wc_get_logger' ) ) {
			// GET_LOCK answers NULL only on a server error; '0' means another batch holds it.
			wc_get_logger()->warning( 'The import lock could not be taken: the database returned no result for GET_LOCK.', array( 'source' => 'dhyan-returns' ) );
		}

		$this->held = '1' === (string) $granted;

		return $this->held;
	}

	/**
	 * Release the lock, only when this instance took it.
	 */
	public function release(): void {
		global $wpdb;

		if ( ! $this->held ) {
			return;
		}
		$this->held = false;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock, not data.
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', self::name() ) );
	}
}
