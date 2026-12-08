<?php
/**
 * Plugin Name:       Dhyan Returns & Exchanges for WooCommerce
 * Plugin URI:        https://dhyansoftware.com/dhyan-returns/
 * Description:       A returns portal for WooCommerce: customers request returns, exchanges or store credit from their account or as guests, and you approve, receive and refund through WooCommerce.
 * Version:           1.1.0
 * Requires at least: 6.6
 * Requires PHP:      8.0
 * Author:            Dhyan Software
 * Author URI:        https://dhyansoftware.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       dhyan-returns
 * Requires Plugins:  woocommerce
 * WC requires at least: 9.5
 * WC tested up to:   11.2
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

define( 'DHYAN_RETURNS_VERSION', '1.1.0' );
define( 'DHYAN_RETURNS_FILE', __FILE__ );
define( 'DHYAN_RETURNS_PATH', plugin_dir_path( __FILE__ ) );
define( 'DHYAN_RETURNS_URL', plugin_dir_url( __FILE__ ) );

/*
 * Version of the extension API (the plugin's actions and filters), passed to
 * add-ons with the `dhyan_returns_loaded` action. Bump only on a breaking
 * change to that contract.
 */
define( 'DHYAN_RETURNS_API', 1 );

/*
 * PHP and WordPress versions first: the rest of the plugin uses PHP 8.0
 * syntax and WordPress 6.6 functions. Too old: an admin notice and nothing
 * else (Requirements.php itself parses on old PHP).
 */
require_once DHYAN_RETURNS_PATH . 'includes/Core/Requirements.php';
if ( ! \DhyanSoftware\Returns\Core\Requirements::platform_ok() ) {
	add_action( 'admin_notices', array( \DhyanSoftware\Returns\Core\Requirements::class, 'render_platform_notice' ) );
	return;
}

require_once DHYAN_RETURNS_PATH . 'includes/Autoloader.php';
\DhyanSoftware\Returns\Autoloader::register( DHYAN_RETURNS_PATH . 'includes/' );

add_action( 'before_woocommerce_init', array( \DhyanSoftware\Returns\Core\Compatibility::class, 'declare' ) );

register_activation_hook( __FILE__, array( \DhyanSoftware\Returns\Core\Installer::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \DhyanSoftware\Returns\Core\Installer::class, 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function (): void {
		\DhyanSoftware\Returns\Core\Plugin::instance()->boot();
	}
);
