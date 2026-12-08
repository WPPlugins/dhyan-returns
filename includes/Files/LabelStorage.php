<?php
/**
 * The protected folder of return label / instructions files.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Files;

defined( 'ABSPATH' ) || exit;

/**
 * Files live in `wp-content/uploads/dhyan-returns/` (per site), outside the
 * media library:
 *
 * - the folder holds a deny-all `.htaccess` (Apache, LiteSpeed) and an empty
 *   `index.php`; every file name is 32 random hex characters plus the type's
 *   extension, so on servers that ignore `.htaccess` (Nginx) a file still
 *   cannot be guessed, and it is never linked: downloads go through
 *   LabelDownload, which checks the capability or ownership;
 * - only names that pass LabelRules::is_stored_name() are ever turned into a
 *   path, read or deleted;
 * - files are written by `wp_handle_upload()` (the PHP user, as WordPress
 *   writes every upload), so the folder is managed with
 *   `WP_Filesystem_Direct`, the same user.
 */
final class LabelStorage {

	/** Folder under the uploads directory. */
	public const FOLDER = 'dhyan-returns';

	/** Deny rules for Apache 2.2 and 2.4 (and LiteSpeed). */
	private const HTACCESS = "# Dhyan Returns: return label files are served only through the plugin's download handler.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\nOptions -Indexes\n";

	/**
	 * The folder's path (no trailing slash), for the current site.
	 */
	public static function dir(): string {
		$uploads = wp_upload_dir( null, false );

		return untrailingslashit( (string) $uploads['basedir'] ) . '/' . self::FOLDER;
	}

	/**
	 * Create the folder and its guard files when missing.
	 *
	 * @return bool Whether the folder exists with both guard files.
	 */
	public static function ensure(): bool {
		$dir = self::dir();
		if ( ! wp_mkdir_p( $dir ) ) {
			return false;
		}

		$fs = self::filesystem();
		if ( ! $fs->exists( $dir . '/.htaccess' ) ) {
			$fs->put_contents( $dir . '/.htaccess', self::HTACCESS, self::file_mode() );
		}
		if ( ! $fs->exists( $dir . '/index.php' ) ) {
			$fs->put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n", self::file_mode() );
		}

		return $fs->exists( $dir . '/.htaccess' ) && $fs->exists( $dir . '/index.php' );
	}

	/**
	 * The path of a stored file, or '' for any name that is not a stored name.
	 *
	 * @param string $name Stored name.
	 */
	public static function path( string $name ): string {
		return LabelRules::is_stored_name( $name ) ? self::dir() . '/' . $name : '';
	}

	/**
	 * Whether a stored file exists.
	 *
	 * @param string $name Stored name.
	 */
	public static function exists( string $name ): bool {
		$path = self::path( $name );

		return '' !== $path && is_file( $path );
	}

	/**
	 * A stored file's contents, or null.
	 *
	 * @param string $name Stored name.
	 */
	public static function contents( string $name ): ?string {
		if ( ! self::exists( $name ) ) {
			return null;
		}

		$contents = self::filesystem()->get_contents( self::path( $name ) );

		return is_string( $contents ) ? $contents : null;
	}

	/**
	 * Delete a stored file (nothing happens for any other name).
	 *
	 * @param string $name Stored name.
	 */
	public static function delete( string $name ): void {
		if ( self::exists( $name ) ) {
			wp_delete_file( self::path( $name ) );
		}
	}

	/**
	 * Delete the whole folder of the current site (opt-in uninstall).
	 *
	 * @return bool Whether the folder is gone.
	 */
	public static function delete_all(): bool {
		$dir = self::dir();
		if ( ! is_dir( $dir ) ) {
			return true;
		}

		return self::filesystem()->rmdir( $dir, true );
	}

	/**
	 * Move an uploaded file into the folder under a random name, through
	 * `wp_handle_upload()` (`$is_upload` true: a real HTTP upload, checked
	 * with `is_uploaded_file()`) or `wp_handle_sideload()` (a local file).
	 * WordPress checks the name and content against LabelRules::MIMES again.
	 *
	 * @param array<string, mixed> $file      The `$_FILES` entry (name, type, tmp_name, error, size).
	 * @param string               $name      Stored name (LabelRules::stored_name()).
	 * @param bool                 $is_upload Whether the file came with this HTTP request.
	 * @return bool Whether the file is stored under that name.
	 */
	public static function store( array $file, string $name, bool $is_upload ): bool {
		if ( ! LabelRules::is_stored_name( $name ) || ! self::ensure() ) {
			return false;
		}

		$dir        = self::dir();
		$upload_dir = static function ( $uploads ) use ( $dir ) {
			if ( ! is_array( $uploads ) ) {
				return $uploads;
			}
			$uploads['path']   = $dir;
			$uploads['subdir'] = '';
			// Never linked; the URL WordPress would build is not used.
			$uploads['url'] = '';

			return $uploads;
		};

		require_once ABSPATH . 'wp-admin/includes/file.php';
		add_filter( 'upload_dir', $upload_dir, PHP_INT_MAX );
		try {
			$overrides = array(
				'test_form'                => false,
				'mimes'                    => LabelRules::MIMES,
				'unique_filename_callback' => static function () use ( $name ): string {
					return $name;
				},
			);
			$result    = $is_upload ? wp_handle_upload( $file, $overrides ) : wp_handle_sideload( $file, $overrides );
		} finally {
			remove_filter( 'upload_dir', $upload_dir, PHP_INT_MAX );
		}

		if ( isset( $result['error'] ) || ! is_string( $result['file'] ?? null ) ) {
			return false;
		}

		if ( wp_normalize_path( $result['file'] ) !== wp_normalize_path( $dir . '/' . $name ) ) {
			wp_delete_file( $result['file'] );
			return false;
		}

		return true;
	}

	/**
	 * The file permissions WordPress uses for new files (as `WP_Filesystem()`
	 * computes `FS_CHMOD_FILE`), when that constant is not defined yet.
	 */
	private static function file_mode(): int {
		return defined( 'FS_CHMOD_FILE' ) ? (int) FS_CHMOD_FILE : ( fileperms( ABSPATH . 'index.php' ) & 0777 | 0644 );
	}

	/**
	 * Direct filesystem access as the PHP user (see the class comment).
	 */
	private static function filesystem(): \WP_Filesystem_Direct {
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		return new \WP_Filesystem_Direct( null );
	}
}
