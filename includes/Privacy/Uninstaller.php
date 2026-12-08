<?php
/**
 * Data removal when the plugin is deleted (opt-in).
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Privacy;

use DhyanSoftware\Returns\Admin\ReturnsPage;
use DhyanSoftware\Returns\Email\Emails;
use DhyanSoftware\Returns\Persistence\Options;
use DhyanSoftware\Returns\Persistence\RequestRepository;
use DhyanSoftware\Returns\Persistence\Schema;
use DhyanSoftware\Returns\Persistence\Transients;
use DhyanSoftware\Returns\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Called by uninstall.php. Per site, and only where the merchant turned on
 * "Delete all Dhyan Returns data when the plugin is deleted" (off by
 * default): the plugin's Action Scheduler actions, its four tables, every
 * option and transient with the `dhyan_returns_` prefix (settings, schema
 * and plugin versions, per-site secret, status counts, rewrite flags,
 * rate-limit counters, form refills), and the settings WooCommerce stores
 * for the plugin's emails. Without the opt-in nothing is removed.
 *
 * Never removed: WooCommerce orders, refunds, order notes, customers and
 * coupons already issued as store credit (planning doc 10 §7).
 *
 * Multisite: the plugin is activated per site, so uninstall walks every site
 * of the network (switch_to_blog) and removes only the data of sites whose
 * own opt-in is on. The users' "per page" screen option of WooCommerce →
 * Returns is user meta shared by the network; it is removed only when no
 * site keeps its data.
 *
 * Must not use the constants of the main plugin file: WordPress does not
 * load it when it runs uninstall.php.
 */
final class Uninstaller {

	/** Option and transient prefix: every name that starts with it is removed. */
	public const PREFIX = 'dhyan_returns_';

	/** Sites per batch on multisite. */
	private const SITES_PER_BATCH = 100;

	/**
	 * Run the uninstall for the current site, or for every site of the network.
	 *
	 * @return array{sites: int, cleaned: int} Sites checked and sites whose data was removed.
	 */
	public static function run(): array {
		$sites   = 0;
		$cleaned = 0;

		if ( ! is_multisite() ) {
			$sites   = 1;
			$cleaned = self::clean_site() ? 1 : 0;
		} else {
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
					++$sites;
					switch_to_blog( (int) $site_id );
					try {
						$cleaned += self::clean_site() ? 1 : 0;
					} finally {
						restore_current_blog();
					}
				}

				$offset += self::SITES_PER_BATCH;
				$full    = count( $ids ) === self::SITES_PER_BATCH;
			} while ( $full );
		}

		if ( $sites > 0 && $cleaned === $sites ) {
			delete_metadata( 'user', 0, ReturnsPage::PER_PAGE_OPTION, '', true );
		}

		return array(
			'sites'   => $sites,
			'cleaned' => $cleaned,
		);
	}

	/**
	 * Whether the current site opted in to data removal.
	 */
	public static function site_opted_in(): bool {
		$settings = get_option( Settings::OPTION, array() );

		return is_array( $settings ) && ! empty( $settings['delete_data_on_uninstall'] );
	}

	/**
	 * Remove the current site's data if its opt-in is on.
	 *
	 * @return bool Whether data was removed.
	 */
	private static function clean_site(): bool {
		if ( ! self::site_opted_in() ) {
			return false;
		}

		// Action Scheduler is loaded only when WooCommerce is active. With WooCommerce inactive the
		// pending actions stay in WooCommerce's table; if WooCommerce runs them later, no callback is
		// hooked (the plugin is gone), so Action Scheduler only logs them as failed.
		if ( Schema::table_exists( Schema::action_scheduler_table() ) ) {
			Scheduler::unschedule_all();
		}

		Schema::drop();

		// The return label / instructions files of this site (M15): the whole protected folder.
		\DhyanSoftware\Returns\Files\LabelStorage::delete_all();

		if ( wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush_group( RequestRepository::CACHE_GROUP );
		}

		// Rate-limit counters (rl_), form refills (refill_) and any other transient of the plugin.
		Transients::delete_with_prefix( self::PREFIX );

		// The settings WooCommerce stores for each of the plugin's emails (M7).
		foreach ( Emails::IDS as $email_id ) {
			delete_option( 'woocommerce_' . $email_id . '_settings' );
		}

		// Last: the settings (with the opt-in), secret, versions, status counts and flags.
		Options::delete_with_prefix( self::PREFIX );

		return true;
	}
}
