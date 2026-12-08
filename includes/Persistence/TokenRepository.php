<?php
/**
 * Storage for one-time access tokens.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Persistence;

use DateTimeImmutable;
use DhyanSoftware\Returns\Domain\RowFormat;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes `{prefix}dhyan_returns_tokens`.
 *
 * Only hashes are stored: the raw token is sent to the customer and never
 * saved, and the email is stored as an HMAC. Issuing and verifying tokens
 * (hashing, lifetimes, rate limits) belongs to the Access layer; this class
 * only stores rows. Token reads are never cached, so a used or expired token
 * cannot be served from a stale cache.
 */
final class TokenRepository {

	public const PURPOSE_GUEST_ACCESS  = 'guest_access';
	public const PURPOSE_START_LINK    = 'start_link';
	public const PURPOSE_GUEST_SESSION = 'guest_session';

	/** Most rows one clean-up statement deletes (M11). */
	public const CLEANUP_LIMIT = 10000;

	/**
	 * All token purposes.
	 *
	 * @return string[]
	 */
	public static function purposes(): array {
		return array( self::PURPOSE_GUEST_ACCESS, self::PURPOSE_START_LINK, self::PURPOSE_GUEST_SESSION );
	}

	/**
	 * Store a token hash.
	 *
	 * @param string            $purpose    One of the PURPOSE_* constants.
	 * @param int               $order_id   WooCommerce order ID (0 if none).
	 * @param string            $email_hash HMAC-SHA256 of the email, 64 hex characters (or empty).
	 * @param string            $token_hash SHA-256 of the raw token, 64 hex characters.
	 * @param DateTimeImmutable $expires_at Expiry time.
	 * @return int Row ID.
	 * @throws \InvalidArgumentException When a value is invalid.
	 * @throws \RuntimeException When the database write fails.
	 */
	public function insert( string $purpose, int $order_id, string $email_hash, string $token_hash, DateTimeImmutable $expires_at ): int {
		global $wpdb;

		if ( ! in_array( $purpose, self::purposes(), true ) ) {
			throw new \InvalidArgumentException( 'Invalid token purpose.' );
		}
		if ( $order_id < 0 ) {
			throw new \InvalidArgumentException( 'Order ID must not be negative.' );
		}
		if ( ! self::is_hash( $token_hash ) || ( '' !== $email_hash && ! self::is_hash( $email_hash ) ) ) {
			throw new \InvalidArgumentException( 'Hashes must be 64 lowercase hex characters.' );
		}

		$row = array(
			'purpose'    => $purpose,
			'order_id'   => $order_id,
			'email_hash' => $email_hash,
			'token_hash' => $token_hash,
			'expires_at' => (string) RowFormat::format_datetime( $expires_at ),
			'used_at'    => null,
			'created_at' => (string) RowFormat::format_datetime( RowFormat::now() ),
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin's own table; $wpdb->insert() prepares the statement.
		$inserted = $wpdb->insert( Schema::table( Schema::TOKENS ), $row, Formats::for_row( $row ) );
		if ( false === $inserted ) {
			throw new \RuntimeException( 'Could not store the token.' );
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * An unused, unexpired token with this hash and purpose.
	 *
	 * @param string $token_hash SHA-256 of the raw token.
	 * @param string $purpose    One of the PURPOSE_* constants.
	 * @return array{id: int, purpose: string, order_id: int, email_hash: string, expires_at: string, created_at: string}|null
	 */
	public function find_valid_by_hash( string $token_hash, string $purpose ): ?array {
		global $wpdb;

		if ( ! self::is_hash( $token_hash ) || ! in_array( $purpose, self::purposes(), true ) ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin's own table; tokens are single-use, so reads must never come from a cache.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, purpose, order_id, email_hash, expires_at, created_at FROM %i WHERE token_hash = %s AND purpose = %s AND used_at IS NULL AND expires_at > %s',
				Schema::table( Schema::TOKENS ),
				$token_hash,
				$purpose,
				RowFormat::format_datetime( RowFormat::now() )
			),
			ARRAY_A
		);

		if ( ! is_array( $row ) ) {
			return null;
		}

		return array(
			'id'         => (int) $row['id'],
			'purpose'    => (string) $row['purpose'],
			'order_id'   => (int) $row['order_id'],
			'email_hash' => (string) $row['email_hash'],
			'expires_at' => (string) $row['expires_at'],
			'created_at' => (string) $row['created_at'],
		);
	}

	/**
	 * Mark a token as used. Only one caller can succeed for a given token.
	 *
	 * @param int $id Row ID.
	 * @return bool True when this call used the token; false when it was already used or does not exist.
	 */
	public function mark_used( int $id ): bool {
		global $wpdb;

		if ( $id < 1 ) {
			return false;
		}

		// The `used_at IS NULL` condition makes the update atomic: a second request affects 0 rows.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin's own table; tokens are never cached.
		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET used_at = %s WHERE id = %d AND used_at IS NULL',
				Schema::table( Schema::TOKENS ),
				RowFormat::format_datetime( RowFormat::now() ),
				$id
			)
		);

		return 1 === $updated;
	}

	/**
	 * Revoke every unused token of an order (access links, start links and
	 * guest sessions) by marking it used.
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @return int Number of tokens revoked.
	 */
	public function revoke_for_order( int $order_id ): int {
		global $wpdb;

		if ( $order_id < 1 ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin's own table; tokens are never cached.
		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET used_at = %s WHERE order_id = %d AND used_at IS NULL',
				Schema::table( Schema::TOKENS ),
				RowFormat::format_datetime( RowFormat::now() ),
				$order_id
			)
		);

		return is_int( $updated ) ? $updated : 0;
	}

	/**
	 * Delete tokens whose expiry time has passed (the daily clean-up, M11;
	 * at most CLEANUP_LIMIT rows per call, the rest on the next day).
	 *
	 * @return int Number of rows deleted.
	 */
	public function delete_expired(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin's own table; tokens are never cached.
		$deleted = $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE expires_at <= %s ORDER BY id ASC LIMIT %d',
				Schema::table( Schema::TOKENS ),
				RowFormat::format_datetime( RowFormat::now() ),
				self::CLEANUP_LIMIT
			)
		);

		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * Delete tokens used (or revoked) before a time (the daily clean-up,
	 * M11). A used token can never be redeemed again, so deleting it changes
	 * nothing for the visitor. At most CLEANUP_LIMIT rows per call.
	 *
	 * @param DateTimeImmutable $before used_at must be earlier than this.
	 * @return int Number of rows deleted.
	 */
	public function delete_used_before( DateTimeImmutable $before ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin's own table; tokens are never cached.
		$deleted = $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE used_at IS NOT NULL AND used_at < %s ORDER BY id ASC LIMIT %d',
				Schema::table( Schema::TOKENS ),
				RowFormat::format_datetime( $before ),
				self::CLEANUP_LIMIT
			)
		);

		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * Delete every token bound to one email (any purpose, used or not): the
	 * privacy eraser (M11). The email is given as its HMAC, as stored; the
	 * `email_hash` index (schema version 2) keeps this from scanning the table.
	 *
	 * @param string $email_hash HMAC-SHA256 of the email, 64 hex characters.
	 * @return int Number of rows deleted.
	 */
	public function delete_by_email_hash( string $email_hash ): int {
		global $wpdb;

		if ( ! self::is_hash( $email_hash ) ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin's own table; tokens are never cached.
		$deleted = $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE email_hash = %s LIMIT %d',
				Schema::table( Schema::TOKENS ),
				$email_hash,
				self::CLEANUP_LIMIT
			)
		);

		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * Whether a string is a lowercase hex SHA-256 digest.
	 *
	 * @param string $hash Value to check.
	 */
	private static function is_hash( string $hash ): bool {
		return 1 === preg_match( '/^[0-9a-f]{64}\z/', $hash );
	}
}
