<?php
/**
 * Plugin bootstrap.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Core;

use DhyanSoftware\Returns\Admin\Admin;
use DhyanSoftware\Returns\Api\Api;
use DhyanSoftware\Returns\Email\Emails;
use DhyanSoftware\Returns\Persistence\Schema;
use DhyanSoftware\Returns\Persistence\StatusCounts;
use DhyanSoftware\Returns\Portal\Pages;
use DhyanSoftware\Returns\Portal\Portal;
use DhyanSoftware\Returns\Privacy\Privacy;

defined( 'ABSPATH' ) || exit;

/**
 * Boots the plugin once WooCommerce is confirmed and its tables are complete.
 */
final class Plugin {

	/**
	 * Single instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Whether boot() has run.
	 *
	 * @var bool
	 */
	private bool $booted = false;

	/**
	 * Get the instance.
	 */
	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Hooked to `plugins_loaded`.
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		if ( ! Requirements::woocommerce_ok() ) {
			add_action( 'admin_notices', array( Requirements::class, 'render_notice' ) );
			return;
		}

		Installer::maybe_upgrade();

		/*
		 * The one gate for every feature that needs the plugin's tables: the
		 * portal (My Account endpoint, shortcode, block, forms), the admin
		 * screens, menus, order panel and column, admin-post handlers, emails,
		 * Action Scheduler jobs (retention, imports), the privacy exporter and
		 * eraser, and the `dhyan_returns_loaded` extension hook. While a table
		 * or column is missing none of them is hooked; only the admin notice
		 * with "Try again" is (Installer retries on later loads). When only an
		 * index is missing ("degraded") everything runs, so customer data
		 * stays reachable (privacy tools above all), and the notice, log and
		 * retries continue until the index exists.
		 */
		$ready = Schema::is_ready();
		InstallNotice::register( $ready );
		if ( ! $ready && ! Installer::tables_usable() ) {
			// Keep the shortcode tag from showing as text on the page.
			add_shortcode( Pages::SHORTCODE, '__return_empty_string' );
			return;
		}

		// Cached status counts (menu bubble): invalidated wherever requests change, storefront included. No query.
		StatusCounts::register();
		// Follow-up batches of an import the merchant started (M17; Action Scheduler runs them outside wp-admin too).
		\DhyanSoftware\Returns\Import\ImportRunner::register();

		Admin::init();
		Portal::init();
		Emails::init();
		Privacy::init();

		/*
		 * No load_plugin_textdomain(): WordPress loads WordPress.org language
		 * packs for the `dhyan-returns` text domain automatically (WP 4.6+), and
		 * Plugin Check flags the call as discouraged.
		 */

		/**
		 * Fires when Dhyan Returns has booted. Extensions register here.
		 *
		 * The action passes the extension API major version (DHYAN_RETURNS_API)
		 * and, since 1.1.0, the extension API facade. Listeners added with one
		 * accepted argument keep receiving the version only; add the listener
		 * with `10, 2` to receive the facade, and check
		 * `$api instanceof \DhyanSoftware\Returns\Api\Api` and `$api->version()`.
		 *
		 * @since 1.0.0
		 * @since 1.1.0 The second argument, the Api facade.
		 *
		 * @param int                            $api_version Value of DHYAN_RETURNS_API (1).
		 * @param \DhyanSoftware\Returns\Api\Api $api         Extension API facade.
		 */
		do_action( 'dhyan_returns_loaded', DHYAN_RETURNS_API, new Api() );
	}
}
