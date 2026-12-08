<?php
/**
 * Database tables and schema version.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Persistence;

defined( 'ABSPATH' ) || exit;

/**
 * The plugin's four tables (docs/planning/09-technical-architecture-proposal.md §4.2).
 *
 * All datetimes are UTC. `data` columns hold small JSON objects in LONGTEXT
 * (a native JSON column type is not available on every MySQL/MariaDB version
 * WordPress supports, and dbDelta cannot compare it reliably).
 *
 * Changes are additive through dbDelta(); bump DB_VERSION for every change.
 * Downgrades are not supported.
 *
 * Versions: 1 = the four tables (1.0.0); 2 = index `email_hash` on the
 * tokens table, for the privacy eraser's delete by email (1.1.0). dbDelta()
 * adds a missing index and leaves an existing one alone, so the upgrade can
 * run any number of times.
 */
final class Schema {

	public const DB_VERSION        = 2;
	public const DB_VERSION_OPTION = 'dhyan_returns_db_version';

	public const REQUESTS      = 'dhyan_returns_requests';
	public const REQUEST_ITEMS = 'dhyan_returns_request_items';
	public const EVENTS        = 'dhyan_returns_events';
	public const TOKENS        = 'dhyan_returns_tokens';

	/**
	 * Whether is_ready() has seen a complete schema in this request.
	 *
	 * @var bool
	 */
	private static bool $ready = false;

	/**
	 * Database error(s) of the last install().
	 *
	 * @var string
	 */
	private static string $last_error = '';

	/**
	 * What the last install() found missing.
	 *
	 * @var string[]
	 */
	private static array $missing = array();

	/**
	 * Full table name for one of the table constants.
	 *
	 * @param string $suffix One of REQUESTS, REQUEST_ITEMS, EVENTS, TOKENS.
	 * @throws \InvalidArgumentException When the suffix is not one of the plugin's tables.
	 */
	public static function table( string $suffix ): string {
		global $wpdb;

		if ( ! in_array( $suffix, self::suffixes(), true ) ) {
			throw new \InvalidArgumentException( 'Unknown table.' );
		}

		return $wpdb->prefix . $suffix;
	}

	/**
	 * Full names of all plugin tables for the current site.
	 *
	 * @return string[]
	 */
	public static function tables(): array {
		return array_map( array( self::class, 'table' ), self::suffixes() );
	}

	/**
	 * Whether a table exists in the current database (the schema check;
	 * uninstall checks Action Scheduler's table before cancelling actions, M11).
	 *
	 * @param string $table Full table name.
	 */
	public static function table_exists( string $table ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema inspection on install and uninstall only; caching would hide the change just made.
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );

		// Case-insensitive: with lower_case_table_names=1 MySQL reports a table of an upper-case prefix in lower case.
		return is_string( $found ) && 0 === strcasecmp( $found, $table );
	}

	/**
	 * Name of Action Scheduler's actions table for the current site.
	 */
	public static function action_scheduler_table(): string {
		global $wpdb;

		return $wpdb->prefix . 'actionscheduler_actions';
	}

	/**
	 * Schema version stored for the current site (0 when not installed).
	 */
	public static function installed_version(): int {
		return (int) get_option( self::DB_VERSION_OPTION, 0 );
	}

	/**
	 * Whether install() needs to run for the current site.
	 */
	public static function needs_upgrade(): bool {
		return self::installed_version() < self::DB_VERSION;
	}

	/**
	 * Whether the tables are complete, so the features that use them may run.
	 *
	 * The schema version is recorded by install() only after missing_parts()
	 * found every table, column and index, and removed when a check fails, so
	 * the stored version is the proof: one autoloaded option, no query. The
	 * answer is kept for the request once it is "yes"; install() forgets it.
	 */
	public static function is_ready(): bool {
		if ( ! self::$ready ) {
			self::$ready = ! self::needs_upgrade();
		}

		return self::$ready;
	}

	/**
	 * Create or update the tables for the current site, then check them.
	 * Safe to run repeatedly.
	 *
	 * The schema version is recorded only when every table has every column
	 * and index of create_statements(); otherwise it is removed, so the next
	 * load tries again (Installer spaces the attempts) and is_ready() stays
	 * false. Database errors are not printed (activation must print nothing)
	 * and not written to the PHP error log; they are kept for last_error().
	 *
	 * The version option is autoloaded because maybe_upgrade() reads it on
	 * every request; an autoloaded option costs no extra query.
	 *
	 * @return string[] Messages from dbDelta() describing the changes made.
	 */
	public static function install(): array {
		global $wpdb, $EZSQL_ERROR;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		self::$ready      = false;
		self::$last_error = '';
		self::$missing    = array();

		$changes = array();
		$errors  = array();
		$logged  = is_array( $EZSQL_ERROR ) ? count( $EZSQL_ERROR ) : 0;
		// Nothing printed from dbDelta() through the check and the version write: a read-only database fails all three.
		$suppress = $wpdb->suppress_errors( true );
		try {
			try {
				$changes = dbDelta( self::create_statements() );
			} catch ( \Throwable $e ) {
				// Strict mysqli reporting (or a filter) can throw: recorded as a failure, never fatal.
				$errors[] = $e->getMessage();
			}
			$errors[] = self::schema_errors( is_array( $EZSQL_ERROR ) ? array_slice( $EZSQL_ERROR, $logged ) : array(), array() === $errors ? (string) $wpdb->last_error : '' );

			try {
				self::$missing = self::missing_parts();
			} catch ( \Throwable $e ) {
				$errors[]      = $e->getMessage();
				self::$missing = array_keys( SchemaSpec::parse_all( self::create_statements() ) );
			}
			self::$last_error = implode( ' | ', array_filter( array_unique( $errors ) ) );

			if ( array() === self::$missing ) {
				update_option( self::DB_VERSION_OPTION, self::DB_VERSION, true );
			} else {
				delete_option( self::DB_VERSION_OPTION );
			}
		} finally {
			$wpdb->suppress_errors( $suppress );
		}

		return $changes;
	}

	/**
	 * What the last install() found missing (empty when complete or not run).
	 *
	 * @return string[]
	 */
	public static function last_missing(): array {
		return self::$missing;
	}

	/**
	 * The database's error message(s) from the last install()'s CREATE or
	 * ALTER statements ('' when there was none).
	 */
	public static function last_error(): string {
		return self::$last_error;
	}

	/**
	 * Every table, column and index of create_statements() that the database
	 * does not have, for the current site (empty when the schema is complete).
	 *
	 * Three prepared queries per table (SHOW TABLES LIKE, SHOW COLUMNS,
	 * SHOW INDEX); run by install() only, never on an ordinary request.
	 *
	 * @return string[] Labels such as "wp_dhyan_returns_events" (table),
	 *                  "wp_dhyan_returns_events.body" (column) or
	 *                  "wp_dhyan_returns_tokens index email_hash".
	 */
	public static function missing_parts(): array {
		global $wpdb;

		$missing = array();
		foreach ( SchemaSpec::parse_all( self::create_statements() ) as $table => $spec ) {
			if ( ! self::table_exists( $table ) ) {
				$missing[] = $table;
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema check right after dbDelta(); caching would hide the change just made.
			$columns = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ), 0 );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema check right after dbDelta(); caching would hide the change just made.
			$indexes = $wpdb->get_col( $wpdb->prepare( 'SHOW INDEX FROM %i', $table ), 2 );

			$missing = array_merge( $missing, SchemaSpec::missing( $table, $spec, $columns, $indexes ) );
		}

		return $missing;
	}

	/**
	 * Drop all plugin tables and the schema version for the current site.
	 *
	 * Only called from uninstall.php after the merchant opted in to data deletion.
	 */
	public static function drop(): void {
		global $wpdb;

		foreach ( self::tables() as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Nothing to cache; removing the plugin's own table on opted-in uninstall; no WordPress API exists.
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
		}

		delete_option( self::DB_VERSION_OPTION );
		self::$ready = false;
	}

	/**
	 * CREATE TABLE statements in dbDelta format (two spaces after PRIMARY KEY,
	 * one key per line, lowercase types).
	 *
	 * @return string[]
	 */
	public static function create_statements(): array {
		global $wpdb;

		$collate  = $wpdb->get_charset_collate();
		$requests = self::table( self::REQUESTS );
		$items    = self::table( self::REQUEST_ITEMS );
		$events   = self::table( self::EVENTS );
		$tokens   = self::table( self::TOKENS );

		return array(
			"CREATE TABLE {$requests} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
public_id char(26) NOT NULL,
number varchar(32) DEFAULT NULL,
type varchar(20) NOT NULL,
order_id bigint(20) unsigned NOT NULL,
customer_id bigint(20) unsigned NOT NULL DEFAULT 0,
customer_email varchar(190) NOT NULL DEFAULT '',
status varchar(20) NOT NULL,
resolution varchar(20) NOT NULL,
source varchar(20) NOT NULL,
currency char(3) NOT NULL DEFAULT '',
due_by datetime DEFAULT NULL,
created_at datetime NOT NULL,
updated_at datetime NOT NULL,
closed_at datetime DEFAULT NULL,
data longtext DEFAULT NULL,
PRIMARY KEY  (id),
UNIQUE KEY public_id (public_id),
UNIQUE KEY number (number),
KEY order_id (order_id),
KEY status_created_at (status,created_at),
KEY customer_id (customer_id),
KEY customer_email (customer_email(64))
) {$collate};",
			"CREATE TABLE {$items} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
request_id bigint(20) unsigned NOT NULL,
order_item_id bigint(20) unsigned NOT NULL,
product_id bigint(20) unsigned NOT NULL DEFAULT 0,
variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
qty int(10) unsigned NOT NULL,
reason_code varchar(40) NOT NULL DEFAULT '',
comment text DEFAULT NULL,
restock tinyint(1) unsigned NOT NULL DEFAULT 0,
data longtext DEFAULT NULL,
PRIMARY KEY  (id),
KEY request_id (request_id),
KEY order_item_id (order_item_id)
) {$collate};",
			"CREATE TABLE {$events} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
request_id bigint(20) unsigned NOT NULL,
type varchar(20) NOT NULL,
visibility varchar(20) NOT NULL,
actor_type varchar(20) NOT NULL,
actor_id bigint(20) unsigned NOT NULL DEFAULT 0,
body text DEFAULT NULL,
data longtext DEFAULT NULL,
created_at datetime NOT NULL,
PRIMARY KEY  (id),
KEY request_created_at (request_id,created_at)
) {$collate};",
			"CREATE TABLE {$tokens} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
purpose varchar(20) NOT NULL,
order_id bigint(20) unsigned NOT NULL DEFAULT 0,
email_hash char(64) NOT NULL DEFAULT '',
token_hash char(64) NOT NULL,
expires_at datetime NOT NULL,
used_at datetime DEFAULT NULL,
created_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY token_hash (token_hash),
KEY expires_at (expires_at),
KEY email_hash (email_hash)
) {$collate};",
		);
	}

	/**
	 * The error messages of the failed CREATE TABLE / ALTER TABLE statements
	 * among wpdb's error log entries (dbDelta()'s DESCRIBE of a table that
	 * does not exist yet is expected to fail and is left out).
	 *
	 * @param array<int|string, mixed> $entries    New entries of wpdb's global error log ($EZSQL_ERROR).
	 * @param string                   $last_error $wpdb->last_error after dbDelta(), used when the log has nothing.
	 */
	private static function schema_errors( array $entries, string $last_error ): string {
		$errors = array();
		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['query'], $entry['error_str'] ) ) {
				continue;
			}
			if ( 1 === preg_match( '/^\s*(CREATE|ALTER)\s+TABLE\b/i', (string) $entry['query'] ) ) {
				$errors[] = (string) $entry['error_str'];
			}
		}
		if ( array() === $errors && '' !== $last_error ) {
			$errors[] = $last_error;
		}

		return implode( ' | ', array_unique( $errors ) );
	}

	/**
	 * Table suffixes in creation order.
	 *
	 * @return string[]
	 */
	private static function suffixes(): array {
		return array( self::REQUESTS, self::REQUEST_ITEMS, self::EVENTS, self::TOKENS );
	}
}
