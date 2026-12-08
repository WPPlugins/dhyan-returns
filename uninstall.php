<?php
/**
 * Uninstall handler.
 *
 * Deletes Dhyan Returns data only when the merchant turned on
 * "Delete all Dhyan Returns data when the plugin is deleted" (off by default),
 * per site (Privacy\Uninstaller): the plugin's Action Scheduler actions, its
 * four tables (Persistence\Schema), every option and transient with the
 * `dhyan_returns_` prefix (settings, versions, the per-site secret, the
 * cached status counts, rewrite flags, rate-limit counters and form refills),
 * the WooCommerce email settings of its own emails and the users' "per page"
 * screen option of WooCommerce → Returns.
 * WooCommerce orders, refunds, order notes, customers and coupons already
 * issued as store credit are never deleted: they are the store's records.
 *
 * Multisite: every site of the network is checked; only sites whose own
 * opt-in is on lose their data.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/includes/Autoloader.php';
\DhyanSoftware\Returns\Autoloader::register( __DIR__ . '/includes/' );

\DhyanSoftware\Returns\Privacy\Uninstaller::run();
