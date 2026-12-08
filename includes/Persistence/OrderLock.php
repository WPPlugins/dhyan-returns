<?php
/**
 * A short database lock per order.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Persistence;

defined( 'ABSPATH' ) || exit;

/**
 * Serialises "check, then write" for one order across PHP processes with a
 * MySQL/MariaDB named lock (`GET_LOCK` / `RELEASE_LOCK`), so two submits of
 * the same form that arrive at the same moment cannot both pass the
 * eligibility re-check before either has stored its items.
 *
 * Named locks belong to the database connection and are released when it
 * closes, so a crashed request never leaves a lock behind. Callers fail closed:
 * when the lock is not granted within the timeout, nothing is written.
 */
final class OrderLock {

	/** Seconds to wait for the lock by default. */
	public const DEFAULT_TIMEOUT = 5;

	/**
	 * Seconds to wait (0 = do not wait).
	 *
	 * @var int
	 */
	private int $timeout;

	/**
	 * Constructor.
	 *
	 * @param int $timeout Seconds to wait for the lock (0 to 30).
	 */
	public function __construct( int $timeout = self::DEFAULT_TIMEOUT ) {
		$this->timeout = max( 0, min( 30, $timeout ) );
	}

	/**
	 * Lock name of an order.
	 *
	 * Named locks are shared by every database on the server, so the name
	 * carries a short hash of the database name and table prefix: two sites on
	 * one MySQL server never wait for each other. At most 48 characters (the
	 * limit is 64).
	 *
	 * @param int $order_id WooCommerce order ID.
	 */
	public static function name( int $order_id ): string {
		global $wpdb;

		$database = defined( 'DB_NAME' ) ? (string) DB_NAME : '';

		return 'dhyan_returns_order_' . max( 0, $order_id ) . '_' . substr( md5( $database . '|' . $wpdb->prefix ), 0, 8 );
	}

	/**
	 * Take the lock of an order.
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @return bool True when this connection holds the lock.
	 */
	public function acquire( int $order_id ): bool {
		global $wpdb;

		if ( $order_id < 1 ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock, not data: it must reach the server every time.
		$granted = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', self::name( $order_id ), $this->timeout ) );

		if ( null === $granted && function_exists( 'wc_get_logger' ) ) {
			// GET_LOCK answers NULL only on a server error; '0' is an ordinary timeout.
			wc_get_logger()->warning( 'The per-order lock could not be taken: the database returned no result for GET_LOCK.', array( 'source' => 'dhyan-returns' ) );
		}

		return '1' === (string) $granted;
	}

	/**
	 * Release the lock of an order (no effect when this connection does not hold it).
	 *
	 * @param int $order_id WooCommerce order ID.
	 */
	public function release( int $order_id ): void {
		global $wpdb;

		if ( $order_id < 1 ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock, not data.
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', self::name( $order_id ) ) );
	}
}
