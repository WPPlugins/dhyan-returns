<?php
/**
 * PSR-4 autoloader for the DhyanSoftware\Returns namespace.
 *
 * The plugin ships no runtime Composer dependencies, so it uses this small
 * autoloader instead of a vendor/ folder.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns;

defined( 'ABSPATH' ) || exit;

/**
 * Maps DhyanSoftware\Returns\Foo\Bar to includes/Foo/Bar.php.
 */
final class Autoloader {

	private const PREFIX = 'DhyanSoftware\\Returns\\';

	/**
	 * Base directory of the namespace, with a trailing slash.
	 *
	 * @var string
	 */
	private static string $base_dir = '';

	/**
	 * Register the autoloader once.
	 *
	 * @param string $base_dir Directory that maps to the namespace root.
	 */
	public static function register( string $base_dir ): void {
		if ( '' !== self::$base_dir ) {
			return;
		}

		self::$base_dir = rtrim( $base_dir, '/\\' ) . '/';
		spl_autoload_register( array( self::class, 'load' ) );
	}

	/**
	 * Load a class file if it belongs to this namespace.
	 *
	 * @param string $class_name Fully qualified class name.
	 */
	public static function load( string $class_name ): void {
		if ( 0 !== strpos( $class_name, self::PREFIX ) ) {
			return;
		}

		$relative = substr( $class_name, strlen( self::PREFIX ) );

		// Only letters, digits, underscores and namespace separators are valid here.
		if ( '' === $relative || 1 !== preg_match( '/^[A-Za-z0-9_\\\\]+\z/', $relative ) ) {
			return;
		}

		$file = self::$base_dir . str_replace( '\\', '/', $relative ) . '.php';

		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
}
