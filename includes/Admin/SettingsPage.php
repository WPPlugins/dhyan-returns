<?php
/**
 * WooCommerce → Settings → Returns.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Admin;

use DhyanSoftware\Returns\Domain\Resolution;
use DhyanSoftware\Returns\Privacy\RetentionRules;
use DhyanSoftware\Returns\Settings\Settings;
use DhyanSoftware\Returns\Settings\SettingsStore;

defined( 'ABSPATH' ) || exit;

/**
 * The "Returns" tab of the WooCommerce settings.
 *
 * Uses WooCommerce's own field types and its enhanced selects, so the page
 * needs no script or style of its own. Field IDs use the array form
 * `dhyan_returns_settings[key]`; the posted array is cleaned as a whole by
 * `Settings::sanitize()` and stored as one option.
 *
 * Who may save: WooCommerce verifies the nonce and `manage_woocommerce`
 * before it fires the save action; both are checked again here. No weaker
 * capability is introduced.
 */
final class SettingsPage extends \WC_Settings_Page {

	/**
	 * Checkbox keys: the browser sends nothing for an unticked box.
	 */
	private const CHECKBOX_KEYS = array( 'enabled', 'completed_email_link', 'delete_data_on_uninstall', 'final_sale_notice' );

	/**
	 * Settings storage.
	 *
	 * @var SettingsStore
	 */
	private SettingsStore $store;

	/**
	 * Constructor.
	 *
	 * @param SettingsStore|null $store Settings storage.
	 */
	public function __construct( ?SettingsStore $store = null ) {
		$this->id    = 'dhyan_returns';
		$this->label = __( 'Returns', 'dhyan-returns' );
		$this->store = $store ?? new SettingsStore();

		parent::__construct();
	}

	/**
	 * Hooked to `woocommerce_get_settings_pages`: add this page to the list.
	 *
	 * @param mixed $pages Settings pages built so far.
	 * @return array<int|string, mixed>
	 */
	public static function register( $pages ): array {
		$pages   = is_array( $pages ) ? $pages : array();
		$pages[] = new self();

		return $pages;
	}

	/**
	 * Settings fields of the (only) section.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	protected function get_settings_for_default_section(): array {
		$settings = $this->store->get();

		$statuses = array();
		foreach ( wc_get_order_statuses() as $key => $label ) {
			$statuses[ (string) $key ] = (string) $label;
		}

		return array(
			array(
				'title' => __( 'Return policy', 'dhyan-returns' ),
				'type'  => 'title',
				'desc'  => __( 'Who can ask for a return, and until when.', 'dhyan-returns' ),
				'id'    => 'dhyan_returns_policy',
			),
			array(
				'title'   => __( 'Returns', 'dhyan-returns' ),
				'desc'    => __( 'Let customers request returns', 'dhyan-returns' ),
				'id'      => self::field_id( 'enabled' ),
				'type'    => 'checkbox',
				'default' => 'yes',
				'value'   => $settings->is_enabled() ? 'yes' : 'no',
			),
			array(
				'title'             => __( 'Return window (days)', 'dhyan-returns' ),
				'desc'              => __( 'How many days customers have to ask for a return. The last day ends at midnight UTC. Enter 0 for no time limit.', 'dhyan-returns' ),
				'desc_tip'          => true,
				'id'                => self::field_id( 'return_window_days' ),
				'type'              => 'number',
				'css'               => 'width: 80px;',
				'default'           => Settings::DEFAULT_WINDOW_DAYS,
				'value'             => $settings->get_return_window_days(),
				'custom_attributes' => array(
					'min'  => '0',
					'max'  => (string) Settings::MAX_WINDOW_DAYS,
					'step' => '1',
				),
			),
			array(
				'title'    => __( 'Count the window from', 'dhyan-returns' ),
				'id'       => self::field_id( 'window_start' ),
				'type'     => 'select',
				'class'    => 'wc-enhanced-select',
				'css'      => 'min-width: 250px;',
				'default'  => Settings::WINDOW_START_COMPLETED,
				'value'    => $settings->get_window_start(),
				'options'  => array(
					Settings::WINDOW_START_COMPLETED => __( 'Order completion date', 'dhyan-returns' ),
					Settings::WINDOW_START_CREATED   => __( 'Order date', 'dhyan-returns' ),
				),
				'desc'     => __( 'Orders that were never completed use the order date.', 'dhyan-returns' ),
				'desc_tip' => true,
			),
			array(
				'title'    => __( 'Orders that can be returned', 'dhyan-returns' ),
				'desc'     => __( 'Only orders with one of these statuses can be returned. If you select none, Completed is used.', 'dhyan-returns' ),
				'desc_tip' => true,
				'id'       => self::field_id( 'eligible_statuses' ),
				'type'     => 'multiselect',
				'class'    => 'wc-enhanced-select',
				'css'      => 'min-width: 350px;',
				'default'  => array( Settings::DEFAULT_STATUS ),
				'value'    => $settings->get_eligible_statuses(),
				'options'  => $statuses,
			),
			array(
				'type' => 'sectionend',
				'id'   => 'dhyan_returns_policy',
			),

			array(
				'title' => __( 'Final sale', 'dhyan-returns' ),
				'type'  => 'title',
				'desc'  => __( 'Products that cannot be returned. A product matches when it, its parent product, one of its categories (including parent categories) or one of its tags is listed. Statutory withdrawals handled by you are not limited by these rules.', 'dhyan-returns' ),
				'id'    => 'dhyan_returns_final_sale',
			),
			array(
				'title'             => __( 'Products', 'dhyan-returns' ),
				'id'                => self::field_id( 'final_sale_product_ids' ),
				'type'              => 'multiselect',
				'class'             => 'wc-product-search',
				'css'               => 'min-width: 350px;',
				'default'           => array(),
				'value'             => self::to_strings( $settings->get_final_sale_product_ids() ),
				'options'           => self::product_options( $settings->get_final_sale_product_ids() ),
				'custom_attributes' => array(
					'data-placeholder' => __( 'Search for a product…', 'dhyan-returns' ),
					'data-action'      => 'woocommerce_json_search_products',
				),
			),
			array(
				'title'   => __( 'Categories', 'dhyan-returns' ),
				'id'      => self::field_id( 'final_sale_category_ids' ),
				'type'    => 'multiselect',
				'class'   => 'wc-enhanced-select',
				'css'     => 'min-width: 350px;',
				'default' => array(),
				'value'   => self::to_strings( $settings->get_final_sale_category_ids() ),
				'options' => self::term_options( 'product_cat' ),
			),
			array(
				'title'   => __( 'Tags', 'dhyan-returns' ),
				'id'      => self::field_id( 'final_sale_tag_ids' ),
				'type'    => 'multiselect',
				'class'   => 'wc-enhanced-select',
				'css'     => 'min-width: 350px;',
				'default' => array(),
				'value'   => self::to_strings( $settings->get_final_sale_tag_ids() ),
				'options' => self::term_options( 'product_tag' ),
			),
			array(
				'title'   => __( 'Notice before buying', 'dhyan-returns' ),
				'desc'    => __( 'Show a final-sale notice on the product page, in the cart and at checkout for these products', 'dhyan-returns' ),
				'id'      => self::field_id( 'final_sale_notice' ),
				'type'    => 'checkbox',
				'default' => 'no',
				'value'   => $settings->shows_final_sale_notice() ? 'yes' : 'no',
			),
			array(
				'title'       => __( 'Notice text', 'dhyan-returns' ),
				'desc'        => __( 'Plain text, at most 200 characters. Leave empty for the default text. It describes your store\'s return policy; it does not change a customer\'s statutory rights.', 'dhyan-returns' ),
				'id'          => self::field_id( 'final_sale_notice_text' ),
				'type'        => 'text',
				'css'         => 'min-width: 350px;',
				'default'     => '',
				'placeholder' => \DhyanSoftware\Returns\Portal\FinalSaleNotice::default_text(),
				'value'       => $settings->get_final_sale_notice_text(),
			),
			array(
				'type' => 'sectionend',
				'id'   => 'dhyan_returns_final_sale',
			),

			array(
				'title' => __( 'Outcomes and reasons', 'dhyan-returns' ),
				'type'  => 'title',
				'id'    => 'dhyan_returns_outcomes',
			),
			array(
				'title'    => __( 'Outcomes customers can choose', 'dhyan-returns' ),
				'desc'     => __( 'Select at least one. If you select none, all are offered.', 'dhyan-returns' ),
				'desc_tip' => true,
				'id'       => self::field_id( 'allowed_resolutions' ),
				'type'     => 'multiselect',
				'class'    => 'wc-enhanced-select',
				'css'      => 'min-width: 350px;',
				'default'  => Resolution::all(),
				'value'    => $settings->get_allowed_resolutions(),
				'options'  => array(
					Resolution::REFUND       => __( 'Refund', 'dhyan-returns' ),
					Resolution::EXCHANGE     => __( 'Exchange', 'dhyan-returns' ),
					Resolution::STORE_CREDIT => __( 'Store credit', 'dhyan-returns' ),
				),
			),
			array(
				'title'             => __( 'Return reasons', 'dhyan-returns' ),
				'desc'              => __( 'One reason per line, up to 20. Customers pick one of these.', 'dhyan-returns' ),
				'desc_tip'          => true,
				'id'                => self::field_id( 'reasons' ),
				'type'              => 'textarea',
				'css'               => 'width: 350px; height: 150px;',
				'default'           => '',
				'value'             => $settings->get_reasons_text(),
				'custom_attributes' => array(
					'rows' => '8',
				),
			),
			array(
				'type' => 'sectionend',
				'id'   => 'dhyan_returns_outcomes',
			),

			array(
				'title' => __( 'Policy information', 'dhyan-returns' ),
				'type'  => 'title',
				'desc'  => __( 'Shown to customers when they ask for a return.', 'dhyan-returns' ),
				'id'    => 'dhyan_returns_information',
			),
			array(
				'title'    => __( 'Return policy page', 'dhyan-returns' ),
				'desc'     => __( 'Customers get a link to this page. Only published pages can be chosen.', 'dhyan-returns' ),
				'desc_tip' => true,
				'id'       => self::field_id( 'policy_page_id' ),
				'type'     => 'single_select_page',
				'class'    => 'wc-enhanced-select-nostd',
				'css'      => 'min-width: 300px;',
				'default'  => 0,
				'value'    => $settings->get_policy_page_id(),
				'args'     => array(
					'post_status' => 'publish',
				),
			),
			array(
				'title'    => __( 'Returns portal page', 'dhyan-returns' ),
				'desc'     => __( 'Page that contains the Returns portal block or the [dhyan_returns_portal] shortcode. Guest links point here.', 'dhyan-returns' ),
				'desc_tip' => true,
				'id'       => self::field_id( 'portal_page_id' ),
				'type'     => 'single_select_page',
				'class'    => 'wc-enhanced-select-nostd',
				'css'      => 'min-width: 300px;',
				'default'  => 0,
				'value'    => $settings->get_portal_page_id(),
				'args'     => array(
					'post_status' => 'publish',
				),
			),
			array(
				'title'    => __( 'Return instructions', 'dhyan-returns' ),
				'desc'     => __( 'How to pack and send the items. Basic formatting and links are allowed.', 'dhyan-returns' ),
				'desc_tip' => true,
				'id'       => self::field_id( 'return_instructions' ),
				'type'     => 'textarea',
				'css'      => 'width: 350px; height: 150px;',
				'default'  => '',
				'value'    => $settings->get_return_instructions(),
			),
			array(
				'title'    => __( 'Return address', 'dhyan-returns' ),
				'desc'     => __( 'Where customers send items back. Plain text, several lines allowed.', 'dhyan-returns' ),
				'desc_tip' => true,
				'id'       => self::field_id( 'return_address' ),
				'type'     => 'textarea',
				'css'      => 'width: 350px; height: 90px;',
				'default'  => '',
				'value'    => $settings->get_return_address(),
			),
			array(
				'type' => 'sectionend',
				'id'   => 'dhyan_returns_information',
			),

			array(
				'title' => __( 'Resolutions', 'dhyan-returns' ),
				'type'  => 'title',
				'id'    => 'dhyan_returns_resolutions',
			),
			array(
				'title'             => __( 'Store credit expiry (days)', 'dhyan-returns' ),
				'desc'              => __( 'Days a store credit coupon stays valid. 0 = no expiry.', 'dhyan-returns' ),
				'desc_tip'          => true,
				'id'                => self::field_id( 'store_credit_expiry_days' ),
				'type'              => 'number',
				'css'               => 'width: 80px;',
				'default'           => 0,
				'value'             => $settings->get_store_credit_expiry_days(),
				'custom_attributes' => array(
					'min'  => '0',
					'max'  => (string) Settings::MAX_CREDIT_EXPIRY,
					'step' => '1',
				),
			),
			array(
				'type' => 'sectionend',
				'id'   => 'dhyan_returns_resolutions',
			),

			array(
				'title' => __( 'Emails', 'dhyan-returns' ),
				'desc'  => __( 'The texts of the return emails are edited in WooCommerce → Settings → Emails.', 'dhyan-returns' ),
				'type'  => 'title',
				'id'    => 'dhyan_returns_emails',
			),
			array(
				'title'   => __( 'Completed order email', 'dhyan-returns' ),
				'desc'    => __( "Add a 'Return items' link to the Completed order email", 'dhyan-returns' ),
				'id'      => self::field_id( 'completed_email_link' ),
				'type'    => 'checkbox',
				'default' => 'yes',
				'value'   => $settings->adds_completed_email_link() ? 'yes' : 'no',
			),
			array(
				'type' => 'sectionend',
				'id'   => 'dhyan_returns_emails',
			),

			array(
				'title' => __( 'Data', 'dhyan-returns' ),
				'type'  => 'title',
				'id'    => 'dhyan_returns_data',
			),
			array(
				'title'             => __( 'Anonymise closed requests after (days)', 'dhyan-returns' ),
				'desc'              => sprintf(
					/* translators: %d: smallest number of days. */
					__( 'Replace the email address, account link, comments and customer messages of rejected, cancelled and completed requests with placeholders this many days after they were closed. Leave empty or 0 to keep them (default). At least %d days when on. You decide how long your store must keep its records; numbers, dates, items, refunds and store credit are kept either way.', 'dhyan-returns' ),
					RetentionRules::MIN_DAYS
				),
				'id'                => self::field_id( 'anonymise_after_days' ),
				'type'              => 'number',
				'css'               => 'width: 80px;',
				'default'           => '',
				'value'             => 0 === $settings->get_anonymise_after_days() ? '' : $settings->get_anonymise_after_days(),
				'placeholder'       => __( 'Off', 'dhyan-returns' ),
				'custom_attributes' => array(
					'min'  => '0',
					'max'  => (string) RetentionRules::MAX_DAYS,
					'step' => '1',
				),
			),
			array(
				'title'   => __( 'Uninstall', 'dhyan-returns' ),
				'desc'    => __( 'Delete all Dhyan Returns data when the plugin is deleted (return requests, history and settings). WooCommerce orders, refunds and coupons are never deleted.', 'dhyan-returns' ),
				'id'      => self::field_id( 'delete_data_on_uninstall' ),
				'type'    => 'checkbox',
				'default' => 'no',
				'value'   => $settings->should_delete_data_on_uninstall() ? 'yes' : 'no',
			),
			array(
				'type' => 'sectionend',
				'id'   => 'dhyan_returns_data',
			),
		);
	}

	/**
	 * Save the settings (WooCommerce fires this for the Returns tab).
	 */
	public function save(): void {
		$this->require_capability();
		check_admin_referer( 'woocommerce-settings' );

		// Another section of this tab (added through `woocommerce_get_sections_dhyan_returns`): WooCommerce saves
		// that section's own fields; the plugin's settings are left exactly as they are (since 1.1.0).
		if ( '' !== self::current_section() ) {
			parent::save();
			return;
		}

		// Sanitized when read: plain text (line breaks kept) for every field, the HTML return instructions with wp_kses_post().
		// Settings::sanitize() (via save_posted()) then allow-lists and limits each key by type.
		$posted = array();
		if ( isset( $_POST[ Settings::OPTION ] ) && is_array( $_POST[ Settings::OPTION ] ) ) {
			$posted = map_deep( wp_unslash( $_POST[ Settings::OPTION ] ), 'sanitize_textarea_field' );
			if ( isset( $_POST[ Settings::OPTION ]['return_instructions'] ) && is_string( $_POST[ Settings::OPTION ]['return_instructions'] ) ) {
				$posted['return_instructions'] = wp_kses_post( wp_unslash( $_POST[ Settings::OPTION ]['return_instructions'] ) );
			}
		}

		$this->save_posted( $posted );
		$this->do_update_options_action();
	}

	/**
	 * The section of this tab being saved or shown ('' = the plugin's own).
	 * WooCommerce sets the global from the `section` query argument
	 * (sanitized with `sanitize_title()` there); it is sanitized again here.
	 */
	public static function current_section(): string {
		$section = $GLOBALS['current_section'] ?? '';

		return is_string( $section ) ? sanitize_title( $section ) : '';
	}

	/**
	 * Turn a posted `dhyan_returns_settings` array into stored settings.
	 *
	 * @param array<string|int, mixed> $posted The array posted by the settings form (already unslashed).
	 * @return array<string, mixed> What was stored.
	 */
	public function save_posted( array $posted ): array {
		$this->require_capability();

		foreach ( self::CHECKBOX_KEYS as $key ) {
			$posted[ $key ] = isset( $posted[ $key ] ) && in_array( $posted[ $key ], array( '1', 1, true, 'yes' ), true );
		}

		if ( isset( $posted['reasons'] ) && is_string( $posted['reasons'] ) ) {
			// Keeps the code of a reason whose label did not change.
			$posted['reasons'] = $this->store->get()->reasons_from_text( $posted['reasons'] );
		}

		$stored = $this->store->save( $posted );

		$typed = $posted['anonymise_after_days'] ?? '';
		if ( is_string( $typed ) && 1 === preg_match( '/^\s*\d{1,18}\s*\z/', $typed ) && (int) $typed > 0 && (int) $typed !== $stored['anonymise_after_days'] && class_exists( 'WC_Admin_Settings' ) ) {
			\WC_Admin_Settings::add_error(
				sprintf(
					/* translators: 1: smallest number of days, 2: largest number of days, 3: number of days that was saved. */
					__( 'Closed requests are anonymised after at least %1$d and at most %2$d days; %3$d days was saved.', 'dhyan-returns' ),
					RetentionRules::MIN_DAYS,
					RetentionRules::MAX_DAYS,
					(int) $stored['anonymise_after_days']
				)
			);
		}

		return $stored;
	}

	/**
	 * Stop unless the current user may manage WooCommerce.
	 */
	private function require_capability(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to save settings.', 'dhyan-returns' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Field ID in array form.
	 *
	 * @param string $key Settings key.
	 */
	private static function field_id( string $key ): string {
		return Settings::OPTION . '[' . $key . ']';
	}

	/**
	 * Strings for the selected values of a multiselect.
	 *
	 * @param int[] $ids IDs.
	 * @return string[]
	 */
	private static function to_strings( array $ids ): array {
		return array_map( 'strval', $ids );
	}

	/**
	 * Options for the product search: only the products already chosen.
	 *
	 * @param int[] $ids Product IDs.
	 * @return array<int, string>
	 */
	private static function product_options( array $ids ): array {
		$options = array();

		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );
			if ( $product instanceof \WC_Product ) {
				$options[ $id ] = wp_strip_all_tags( $product->get_formatted_name() );
			}
		}

		return $options;
	}

	/**
	 * Options for a term multiselect, empty terms included.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return array<int, string>
	 */
	private static function term_options( string $taxonomy ): array {
		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'orderby'    => 'name',
			)
		);

		$options = array();
		if ( ! is_array( $terms ) ) {
			return $options;
		}

		foreach ( $terms as $term ) {
			$options[ $term->term_id ] = $term->name;
		}

		return $options;
	}
}
