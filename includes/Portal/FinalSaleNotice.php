<?php
/**
 * The final-sale notice customers see before buying.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Portal;

use DhyanSoftware\Returns\Eligibility\EligibilityRules;
use DhyanSoftware\Returns\Eligibility\EligibilityService;
use DhyanSoftware\Returns\Settings\Settings;
use DhyanSoftware\Returns\Settings\SettingsStore;

defined( 'ABSPATH' ) || exit;

/**
 * With the setting "Notice before buying" on (off by default), a product
 * that matches the store's final-sale rules (the products, categories and
 * tags of the Returns settings, through EligibilityRules::matches_final_sale(),
 * the same rule that blocks such lines in the returns portal) shows the
 * notice text:
 *
 * - on the product page, before the add-to-cart form
 *   (`woocommerce_before_add_to_cart_form`: classic themes, and block themes
 *   through WooCommerce's Add to Cart form blocks), so a product that cannot
 *   be bought shows nothing;
 * - in the cart, the checkout and the mini-cart as an item detail
 *   (`woocommerce_get_item_data`: classic templates and the Cart and Checkout
 *   blocks alike).
 *
 * Display only: it changes no price, order or eligibility, and it is never a
 * statement about statutory rights (a withdrawal is never limited by
 * final-sale rules). The text is plain and escaped when printed; no asset is
 * loaded for it.
 */
final class FinalSaleNotice {

	/**
	 * Settings of this page load.
	 *
	 * @var Settings|null
	 */
	private static ?Settings $settings = null;

	/**
	 * Hook the two places (the callbacks check the setting first).
	 */
	public static function register(): void {
		add_action( 'woocommerce_before_add_to_cart_form', array( self::class, 'product_page' ) );
		add_filter( 'woocommerce_get_item_data', array( self::class, 'item_data' ), 10, 2 );
	}

	/**
	 * The default text, when the merchant left the field empty.
	 */
	public static function default_text(): string {
		return __( 'Final sale: this item is not covered by our return policy.', 'dhyan-returns' );
	}

	/**
	 * The text shown ('' when the notice is off).
	 *
	 * @param Settings|null $settings Settings (default: the stored ones).
	 */
	public static function text( ?Settings $settings = null ): string {
		$settings = $settings ?? self::settings();
		if ( ! $settings->shows_final_sale_notice() ) {
			return '';
		}

		$text = $settings->get_final_sale_notice_text();

		return '' === $text ? self::default_text() : $text;
	}

	/**
	 * Whether a product is final sale under the store's rules (a variation by
	 * itself or its parent; categories and tags of the parent).
	 *
	 * @param \WC_Product   $product  Product.
	 * @param Settings|null $settings Settings (default: the stored ones).
	 */
	public static function applies( \WC_Product $product, ?Settings $settings = null ): bool {
		$settings  = $settings ?? self::settings();
		$parent_id = (int) $product->get_parent_id();
		$terms     = EligibilityService::product_terms( $parent_id > 0 ? $parent_id : (int) $product->get_id() );

		return EligibilityRules::matches_final_sale( (int) $product->get_id(), $parent_id, $terms['categories'], $terms['tags'], $settings );
	}

	/**
	 * Hooked: print the notice on the product page.
	 */
	public static function product_page(): void {
		$text    = self::text();
		$product = $GLOBALS['product'] ?? null;
		if ( '' === $text || ! $product instanceof \WC_Product || ! self::applies( $product ) ) {
			return;
		}

		echo '<p class="dhyan-returns-final-sale"><strong>' . esc_html( $text ) . '</strong></p>';
	}

	/**
	 * Hooked: add the notice to a cart item's details.
	 *
	 * @param mixed $item_data Item details so far.
	 * @param mixed $cart_item Cart item.
	 * @return mixed
	 */
	public static function item_data( $item_data, $cart_item = array() ) {
		if ( ! is_array( $item_data ) || ! is_array( $cart_item ) || ! ( $cart_item['data'] ?? null ) instanceof \WC_Product ) {
			return $item_data;
		}

		$text = self::text();
		if ( '' === $text || ! self::applies( $cart_item['data'] ) ) {
			return $item_data;
		}

		$item_data[] = array(
			'key'   => __( 'Returns', 'dhyan-returns' ),
			'value' => $text,
		);

		return $item_data;
	}

	/**
	 * The stored settings, read once per page load.
	 */
	private static function settings(): Settings {
		if ( null === self::$settings ) {
			self::$settings = ( new SettingsStore() )->get();
		}

		return self::$settings;
	}

	/**
	 * Forget the settings read for this page load (after a save, and in tests).
	 */
	public static function reset(): void {
		self::$settings = null;
	}
}
