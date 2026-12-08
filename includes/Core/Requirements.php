<?php
/**
 * Runtime requirement checks.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Checks PHP, WordPress and WooCommerce before anything else runs.
 *
 * WordPress refuses to activate the plugin on a PHP or WordPress version
 * older than the header's `Requires PHP` / `Requires at least`, and
 * `Requires Plugins: woocommerce` stops activation without WooCommerce on
 * WordPress 6.5+. All three can still change after activation (a host moves
 * the site to an older PHP, WooCommerce is deactivated or downgraded), so the
 * plugin checks again on every load and stays dormant with an admin notice.
 *
 * The main plugin file loads this class before the autoloader, so it must
 * stay parseable by old PHP (WordPress 6.6 runs on PHP 7.2.24): no typed
 * properties, union types, named arguments or other PHP 7.4+/8.0 syntax here.
 * Unit test RequirementsTest keeps the minimums equal to the headers.
 */
final class Requirements {

	/** Same as `Requires PHP` in dhyan-returns.php and readme.txt. */
	public const MIN_PHP_VERSION = '8.0';

	/** Same as `Requires at least` in dhyan-returns.php and readme.txt. */
	public const MIN_WP_VERSION = '6.6';

	/** Same as `WC requires at least` in dhyan-returns.php. */
	public const MIN_WC_VERSION = '9.5';

	/**
	 * Whether PHP and WordPress are recent enough to load the plugin's code.
	 *
	 * @param string|null $php_version PHP version (tests); default the running PHP.
	 * @param string|null $wp_version  WordPress version (tests); default the running WordPress.
	 */
	public static function platform_ok( $php_version = null, $wp_version = null ): bool {
		$php = null === $php_version ? PHP_VERSION : (string) $php_version;
		$wp  = null === $wp_version ? ( isset( $GLOBALS['wp_version'] ) ? (string) $GLOBALS['wp_version'] : '0' ) : (string) $wp_version;

		return version_compare( $php, self::MIN_PHP_VERSION, '>=' ) && version_compare( $wp, self::MIN_WP_VERSION, '>=' );
	}

	/**
	 * Admin notice shown while PHP or WordPress is too old (nothing else of
	 * the plugin is loaded then).
	 */
	public static function render_platform_notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: 1: minimum PHP version, 2: minimum WordPress version, 3: the site's PHP version, 4: the site's WordPress version. */
					__( 'Dhyan Returns & Exchanges needs PHP %1$s or later and WordPress %2$s or later (this site runs PHP %3$s and WordPress %4$s). The plugin is inactive until then; ask your hosting provider to update PHP, or update WordPress.', 'dhyan-returns' ),
					self::MIN_PHP_VERSION,
					self::MIN_WP_VERSION,
					PHP_VERSION,
					isset( $GLOBALS['wp_version'] ) ? (string) $GLOBALS['wp_version'] : ''
				)
			)
		);
	}

	/**
	 * Whether WooCommerce is loaded at a supported version.
	 */
	public static function woocommerce_ok(): bool {
		if ( ! class_exists( 'WooCommerce' ) || ! defined( 'WC_VERSION' ) ) {
			return false;
		}

		return version_compare( (string) WC_VERSION, self::MIN_WC_VERSION, '>=' );
	}

	/**
	 * Admin notice shown while the plugin is dormant.
	 */
	public static function render_notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: %s: minimum WooCommerce version, for example 9.5. */
					__( 'Dhyan Returns & Exchanges needs WooCommerce %s or later to be installed and active. The plugin is inactive until then.', 'dhyan-returns' ),
					self::MIN_WC_VERSION
				)
			)
		);
	}
}
