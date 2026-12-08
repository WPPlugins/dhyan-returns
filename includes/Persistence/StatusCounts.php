<?php
/**
 * Cached request counts per status.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Persistence;

use DhyanSoftware\Returns\Domain\Status;

defined( 'ABSPATH' ) || exit;

/**
 * `RequestRepository::count_by_status()` behind a cache, for the menu count
 * bubble that every admin page prints (09 §8: "counts cached per status in
 * object cache, invalidated on transition"; 09 §10: no query added on other
 * admin pages).
 *
 * Storage: the object cache (group `dhyan_returns`) for at most one hour.
 * Without a persistent object cache that cache lives for one request only,
 * so the value is also kept in a small AUTOLOADED option
 * `dhyan_returns_status_counts` (`expires` + `counts`): WordPress reads it
 * with the other autoloaded options, so a warm admin page adds no query at
 * all. With a persistent object cache only the object cache is used.
 *
 * Invalidated after a request is created and after every status change
 * (both hooks fire after the commit): the option is marked stale (kept, so
 * it stays autoloaded; writing the same marker twice is a no-op) and the
 * next admin page recomputes it with one GROUP BY query. `invalidate()` is
 * the single entry point for later deletions (M11).
 *
 * Known race (accepted): a page that counted just before another request's
 * commit can store its older value after that request's invalidation. The
 * value is then wrong until the next create or status change, at most one
 * hour (`expires`).
 */
final class StatusCounts {

	public const CACHE_KEY = 'status_counts';

	public const OPTION = 'dhyan_returns_status_counts';

	public const TTL = HOUR_IN_SECONDS;

	/**
	 * Values read in this request (also without an object cache).
	 *
	 * @var array<string, int>|null
	 */
	private static ?array $memo = null;

	/**
	 * Hook the invalidation (front end and admin: requests are created and
	 * cancelled on the storefront too). Adds no query.
	 */
	public static function register(): void {
		add_action( 'dhyan_returns_request_created', array( self::class, 'invalidate' ), 10, 0 );
		add_action( 'dhyan_returns_status_changed', array( self::class, 'invalidate' ), 10, 0 );
	}

	/**
	 * Count per status (every Status value => count).
	 *
	 * @param RequestRepository|null $requests Request storage (for tests).
	 * @return array<string, int>
	 */
	public static function get( ?RequestRepository $requests = null ): array {
		if ( null !== self::$memo ) {
			return self::$memo;
		}

		$counts = self::valid( wp_cache_get( self::CACHE_KEY, RequestRepository::CACHE_GROUP ) );
		if ( null !== $counts ) {
			self::$memo = $counts;
			return $counts;
		}

		$external = wp_using_ext_object_cache();
		$counts   = $external ? null : self::stored( get_option( self::OPTION, null ) );
		if ( null === $counts ) {
			$counts = ( $requests ?? new RequestRepository() )->count_by_status();
			if ( ! $external ) {
				update_option(
					self::OPTION,
					array(
						'expires' => time() + self::TTL,
						'counts'  => $counts,
					),
					true
				);
			}
		}

		wp_cache_set( self::CACHE_KEY, $counts, RequestRepository::CACHE_GROUP, self::TTL );
		self::$memo = $counts;

		return $counts;
	}

	/**
	 * Forget the cached counts (the next read runs one GROUP BY query).
	 */
	public static function invalidate(): void {
		self::$memo = null;
		wp_cache_delete( self::CACHE_KEY, RequestRepository::CACHE_GROUP );
		if ( ! wp_using_ext_object_cache() ) {
			update_option( self::OPTION, self::stale(), true );
		}
	}

	/**
	 * Whether no cached value would be used by the next read (for tests).
	 */
	public static function is_cleared(): bool {
		if ( false !== wp_cache_get( self::CACHE_KEY, RequestRepository::CACHE_GROUP ) ) {
			return false;
		}

		return wp_using_ext_object_cache() || null === self::stored( get_option( self::OPTION, null ) );
	}

	/**
	 * Forget only this request's copy (the object cache and the option
	 * stay). For tests.
	 */
	public static function forget_request_cache(): void {
		self::$memo = null;
	}

	/**
	 * The marker of a stale option (no counts, expired).
	 *
	 * @return array{expires: int, counts: array<string, int>}
	 */
	private static function stale(): array {
		return array(
			'expires' => 0,
			'counts'  => array(),
		);
	}

	/**
	 * The counts kept in the option, or null when missing, expired or malformed.
	 *
	 * @param mixed $value Option value.
	 * @return array<string, int>|null
	 */
	private static function stored( $value ): ?array {
		if ( ! is_array( $value ) || ! isset( $value['expires'], $value['counts'] ) || ! is_int( $value['expires'] ) || $value['expires'] <= time() ) {
			return null;
		}

		return self::valid( $value['counts'] );
	}

	/**
	 * A cached value if it has exactly the Status keys with counts ≥ 0.
	 *
	 * @param mixed $value Cached value.
	 * @return array<string, int>|null
	 */
	private static function valid( $value ): ?array {
		if ( ! is_array( $value ) ) {
			return null;
		}

		$counts = array();
		foreach ( Status::all() as $status ) {
			if ( ! isset( $value[ $status ] ) || ! is_int( $value[ $status ] ) || $value[ $status ] < 0 ) {
				return null;
			}
			$counts[ $status ] = $value[ $status ];
		}

		return count( $value ) === count( $counts ) ? $counts : null;
	}
}
