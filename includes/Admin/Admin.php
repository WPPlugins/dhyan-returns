<?php
/**
 * Admin wiring.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the admin-only parts. Nothing is registered on the storefront.
 */
final class Admin {

	/**
	 * Hooked from Plugin::boot().
	 *
	 * `SettingsPage` extends a WooCommerce admin class that does not exist on
	 * the storefront, so it is only named here (never loaded) and WooCommerce
	 * instantiates it through the filter when the settings screens are built.
	 *
	 * WooCommerce → Returns (M8): the menu, its screen option and stylesheet,
	 * and the merchant's admin-post actions (admin-post.php is an admin
	 * request, so `is_admin()` is true there too).
	 *
	 * WooCommerce order withdrawal companion (M10): its admin-post action;
	 * the views are part of WooCommerce → Returns.
	 *
	 * Order screens (M9): the read-only "Return requests" panel on the order
	 * edit screen and the "Returns" column of the orders list, both storages.
	 */
	public static function init(): void {
		if ( ! is_admin() ) {
			return;
		}

		add_filter( 'woocommerce_get_settings_pages', array( SettingsPage::class, 'register' ) );

		ReturnsPage::init();
		ActionHandlers::register();
		WithdrawalHandler::register();
		// The CSV export of return requests (M16).
		CsvExport::register();
		// The importer's steps (M17).
		ImportHandler::register();
		// The merchant's download of a return label / instructions file (M15).
		\DhyanSoftware\Returns\Files\LabelDownload::register_admin();
		OrderPanel::init();
		OrderColumn::init();
	}
}
