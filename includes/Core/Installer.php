<?php
/**
 * Activation and schema versioning.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Core;

use DhyanSoftware\Returns\Persistence\Schema;
use DhyanSoftware\Returns\Persistence\SchemaSpec;
use DhyanSoftware\Returns\Portal\Portal;
use DhyanSoftware\Returns\Privacy\Scheduler;

defined( 'ABSPATH' ) || exit;

/**
 * Creates the tables on activation and upgrades them after a plugin update.
 *
 * The plugin version and the schema version are recorded only after
 * Schema::install() found every table, column and index. Until then the
 * plugin keeps its features off (Plugin::boot()), stores what went wrong in
 * ERROR_OPTION for the admin notice (InstallNotice), logs a failure to
 * WooCommerce → Status → Logs (source `dhyan-returns`) when it differs from
 * the one recorded before, and tries again on a later load, at most once per
 * UPGRADE_LOCK_TTL, or at once with the notice's "Try again" button. A
 * failure recorded by an older release (another schema version) does not
 * wait for the spacing: the new release tries at once.
 *
 * Multisite: tables are per site. Activating on one site installs that site's
 * tables. Network activation is not supported in 1.0, so activation does not
 * loop over every site; if the plugin is network-activated anyway, each site
 * gets its tables the first time the plugin loads there (maybe_upgrade()).
 */
final class Installer {

	public const VERSION_OPTION = 'dhyan_returns_version';

	/** Lock option of the schema upgrade (removed by the uninstaller with the prefix). */
	public const UPGRADE_LOCK_OPTION = 'dhyan_returns_upgrading';

	/** Seconds after which a held upgrade lock no longer blocks a new attempt. */
	public const UPGRADE_LOCK_TTL = 300;

	/**
	 * What the last failed install attempt found (time, missing parts,
	 * database error, whether it blocks the features, the schema version of
	 * the code that tried); removed when an attempt completes. Not
	 * autoloaded: read only while the schema is incomplete.
	 */
	public const ERROR_OPTION = 'dhyan_returns_install_error';

	/** Source name of the WooCommerce log entries. */
	public const LOG_SOURCE = 'dhyan-returns';

	/**
	 * Sites read per query on a network deactivation.
	 */
	private const SITES_PER_BATCH = 100;

	/**
	 * Activation hook callback.
	 *
	 * @param mixed $network_wide Whether the plugin is being network-activated (passed by WordPress).
	 */
	public static function activate( $network_wide = false ): void {
		if ( is_multisite() && (bool) $network_wide ) {
			return;
		}

		// Prints nothing and throws nothing: a failure is recorded for the admin notice.
		$complete = self::install();

		// The My Account endpoint is registered on the next request that boots the portal; flush there.
		Portal::schedule_flush();

		// The daily privacy / clean-up action (M11), only once its tables exist. Activation runs after `init`.
		if ( $complete || self::tables_usable() ) {
			Scheduler::ensure_daily_on_init();
		}
	}

	/**
	 * Deactivation hook callback: cancel the plugin's Action Scheduler
	 * actions, so none runs while the plugin is inactive. Data is kept;
	 * activating again schedules the daily action again.
	 *
	 * A network deactivation cancels them on every site of the network
	 * (M13-lite: it used to cancel only the current site's), in batches of
	 * 100 sites, only where the site has Action Scheduler's table
	 * (WooCommerce active there at some point).
	 *
	 * @param mixed $network_wide Whether the plugin is being network-deactivated (passed by WordPress).
	 */
	public static function deactivate( $network_wide = false ): void {
		if ( ! is_multisite() || ! (bool) $network_wide ) {
			Scheduler::unschedule_all();
			return;
		}

		$offset = 0;
		do {
			$ids = get_sites(
				array(
					'fields'                 => 'ids',
					'number'                 => self::SITES_PER_BATCH,
					'offset'                 => $offset,
					'orderby'                => 'id',
					'update_site_meta_cache' => false,
				)
			);

			foreach ( $ids as $site_id ) {
				switch_to_blog( (int) $site_id );
				try {
					if ( Schema::table_exists( Schema::action_scheduler_table() ) ) {
						Scheduler::unschedule_all();
					}
				} finally {
					restore_current_blog();
				}
			}

			$offset += self::SITES_PER_BATCH;
			$full    = count( $ids ) === self::SITES_PER_BATCH;
		} while ( $full );
	}

	/**
	 * Run install() when the stored schema version is older than the code
	 * (after an update, or while an earlier attempt has not completed).
	 *
	 * Called on `plugins_loaded` once requirements pass; costs one autoloaded
	 * option read when nothing needs doing.
	 */
	public static function maybe_upgrade(): void {
		if ( ! Schema::needs_upgrade() || ! self::take_upgrade_lock() ) {
			return;
		}

		// Action Scheduler is ready only on `init`.
		if ( self::install() || self::tables_usable() ) {
			Scheduler::ensure_daily_on_init();
		}
	}

	/**
	 * Try the installation again now, whatever the lock says (the admin
	 * notice's "Try again"; the caller checks capability and nonce).
	 *
	 * @return bool Whether the schema is complete now.
	 */
	public static function retry(): bool {
		$complete = self::install();
		if ( $complete || self::tables_usable() ) {
			Scheduler::ensure_daily_on_init();
		}

		return $complete;
	}

	/**
	 * Whether the features may run: the schema is complete, or the last
	 * attempt found every table and column and only an index missing
	 * ("degraded": a missing index makes some queries slower, and the
	 * customer data in the tables must stay reachable, above all by the
	 * privacy exporter and eraser). While degraded the version stays
	 * unrecorded, so attempts, log entries and the notice continue.
	 * A record written by another schema version (an update since) says
	 * nothing about the columns this code needs, so it counts as blocking
	 * until this version's own attempt has run.
	 *
	 * Costs nothing when the schema is complete (autoloaded version); while
	 * it is not, one read of the failure record (memoised by WordPress's
	 * option cache), no SHOW query.
	 */
	public static function tables_usable(): bool {
		if ( Schema::is_ready() ) {
			return true;
		}

		return self::record_usable( self::last_failure() );
	}

	/**
	 * Whether a failure record lets the features run: it exists, only
	 * indexes were missing, and this code's schema version wrote it.
	 * Pure (unit-tested).
	 *
	 * @internal
	 * @param array{time: int, missing: string[], error: string, blocking: bool, db_version: int}|null $failure Failure record (last_failure()).
	 */
	public static function record_usable( ?array $failure ): bool {
		return null !== $failure && ! $failure['blocking'] && Schema::DB_VERSION === $failure['db_version'];
	}

	/**
	 * What the last failed attempt recorded, or null when there is none.
	 * `blocking` is true when a table or column is missing (or the check
	 * could not run), false when only indexes are missing. `db_version` is
	 * the schema version of the code that recorded it (0 when unknown).
	 *
	 * @return array{time: int, missing: string[], error: string, blocking: bool, db_version: int}|null
	 */
	public static function last_failure(): ?array {
		return self::parse_failure( get_option( self::ERROR_OPTION, null ) );
	}

	/**
	 * The stored failure record in its normalised shape (null when there is
	 * none). Pure (unit-tested).
	 *
	 * @internal
	 * @param mixed $stored Stored option value.
	 * @return array{time: int, missing: string[], error: string, blocking: bool, db_version: int}|null
	 */
	public static function parse_failure( $stored ): ?array {
		if ( ! is_array( $stored ) ) {
			return null;
		}

		return array(
			'time'       => isset( $stored['time'] ) ? (int) $stored['time'] : 0,
			'missing'    => isset( $stored['missing'] ) && is_array( $stored['missing'] ) ? array_values( array_map( 'strval', $stored['missing'] ) ) : array(),
			'error'      => isset( $stored['error'] ) ? (string) $stored['error'] : '',
			'blocking'   => ! isset( $stored['blocking'] ) || (bool) $stored['blocking'],
			'db_version' => isset( $stored['db_version'] ) ? (int) $stored['db_version'] : 0,
		);
	}

	/**
	 * One upgrade at a time per site: two requests right after an update would
	 * otherwise both run dbDelta(), and the second ALTER would fail. The option
	 * is added with add_option(), which fails when it exists.
	 *
	 * A lock younger than UPGRADE_LOCK_TTL blocks, except the spacing lock
	 * left by a failure that an older release recorded (another schema
	 * version, lock not newer than the record): a new release gets an
	 * immediate attempt. A lock taken after that record (this release's
	 * attempt in flight) still blocks.
	 */
	private static function take_upgrade_lock(): bool {
		if ( add_option( self::UPGRADE_LOCK_OPTION, (string) time(), '', false ) ) {
			return true;
		}

		$held = get_option( self::UPGRADE_LOCK_OPTION, '' );
		if ( is_string( $held ) && 1 === preg_match( '/^\d{1,12}\z/', $held ) && (int) $held > time() - self::UPGRADE_LOCK_TTL ) {
			if ( ! self::lock_yields_to_new_release( (int) $held, self::last_failure() ) ) {
				return false;
			}
		}

		delete_option( self::UPGRADE_LOCK_OPTION );

		return add_option( self::UPGRADE_LOCK_OPTION, (string) time(), '', false );
	}

	/**
	 * Whether a held, unexpired lock was left by a failure that another
	 * schema version recorded (the lock is not newer than the record), so
	 * this release may take it at once. Pure (unit-tested).
	 *
	 * @internal
	 * @param int                                                                                      $held    Time stored in the lock.
	 * @param array{time: int, missing: string[], error: string, blocking: bool, db_version: int}|null $failure Failure record (last_failure()).
	 */
	public static function lock_yields_to_new_release( int $held, ?array $failure ): bool {
		return null !== $failure && Schema::DB_VERSION !== $failure['db_version'] && $held <= $failure['time'];
	}

	/**
	 * Create or update the tables for the current site and record the plugin
	 * version, only when the schema is complete.
	 *
	 * On success the failure record and the upgrade lock are removed. On
	 * failure the lock is (re)set to now, so automatic attempts wait
	 * UPGRADE_LOCK_TTL, and the failure is recorded for the admin notice
	 * (with this code's schema version) and logged when it differs from the
	 * previous record. Database errors of these option writes are not
	 * printed either (activation must print nothing).
	 *
	 * @return bool Whether the schema is complete.
	 */
	private static function install(): bool {
		global $wpdb;

		$thrown = '';
		try {
			Schema::install();
		} catch ( \Throwable $e ) {
			// Schema::install() catches what dbDelta() and the check throw; this is the last net (options API, a filter).
			$thrown = $e->getMessage();
		}

		$suppress = $wpdb->suppress_errors( true );
		try {
			if ( '' === $thrown && Schema::is_ready() ) {
				update_option( self::VERSION_OPTION, DHYAN_RETURNS_VERSION, false );
				delete_option( self::ERROR_OPTION );
				delete_option( self::UPGRADE_LOCK_OPTION );

				return true;
			}

			update_option( self::UPGRADE_LOCK_OPTION, (string) time(), false );

			$missing  = '' === $thrown ? Schema::last_missing() : array();
			$failure  = array(
				'time'       => time(),
				'missing'    => $missing,
				'error'      => trim( Schema::last_error() . ( '' === $thrown ? '' : ' | ' . $thrown ), ' |' ),
				'blocking'   => '' !== $thrown || array() === $missing || array() !== SchemaSpec::blocking( $missing ),
				'db_version' => Schema::DB_VERSION,
			);
			$previous = self::last_failure();
			update_option( self::ERROR_OPTION, $failure, false );
			if ( null === $previous || ! self::same_failure( $previous, $failure ) ) {
				self::log_failure( $failure );
			}
		} finally {
			$wpdb->suppress_errors( $suppress );
		}

		return false;
	}

	/**
	 * Whether two failure records are the same failure for the log: equal
	 * in everything but the time (blocking flag, missing parts, database
	 * error, schema version). Pure (unit-tested).
	 *
	 * @internal
	 * @param array{time: int, missing: string[], error: string, blocking: bool, db_version: int} $a One record.
	 * @param array{time: int, missing: string[], error: string, blocking: bool, db_version: int} $b The other.
	 */
	public static function same_failure( array $a, array $b ): bool {
		return $a['blocking'] === $b['blocking']
			&& array_values( $a['missing'] ) === array_values( $b['missing'] )
			&& $a['error'] === $b['error']
			&& $a['db_version'] === $b['db_version'];
	}

	/**
	 * One WooCommerce log entry for a failure that differs from the one
	 * recorded before (repeated identical attempts log nothing more; the
	 * record's time still moves). Skipped when WooCommerce is not loaded,
	 * for example an activation without it; the admin notice still shows
	 * the details.
	 *
	 * @param array{time: int, missing: string[], error: string, blocking: bool, db_version: int} $failure Failure record.
	 */
	private static function log_failure( array $failure ): void {
		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}

		wc_get_logger()->error(
			sprintf(
				'%1$s Missing: %2$s. Database error: %3$s',
				$failure['blocking'] ? 'Dhyan Returns could not create or update its database tables; the plugin stays switched off and tries again later.' : 'Dhyan Returns could not add a database index; the plugin keeps working (some queries are slower) and tries again later.',
				implode( ', ', $failure['missing'] ),
				'' === $failure['error'] ? '(none reported)' : $failure['error']
			),
			array( 'source' => self::LOG_SOURCE )
		);
	}
}
