<?php
/**
 * WooCommerce feature compatibility declarations.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Core;

use Automattic\WooCommerce\Utilities\FeaturesUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Declares HPOS and Cart/Checkout blocks compatibility.
 *
 * The plugin never reads orders from wp_posts/wp_postmeta (all order access is
 * through WooCommerce CRUD), and it does not change cart or checkout.
 */
final class Compatibility {

	/**
	 * Hooked to `before_woocommerce_init`.
	 */
	public static function declare(): void {
		if ( ! class_exists( FeaturesUtil::class ) ) {
			return;
		}

		FeaturesUtil::declare_compatibility( 'custom_order_tables', DHYAN_RETURNS_FILE, true );
		FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', DHYAN_RETURNS_FILE, true );
	}
}
