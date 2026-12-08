<?php
/**
 * What Settings needs from WordPress, behind an interface.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress and WooCommerce lookups used while sanitizing settings.
 *
 * `Settings` is plain PHP so its rules can be unit-tested without WordPress.
 * Everything it must ask WordPress (which order statuses exist, whether a page
 * is published, how to strip unsafe text) goes through this interface;
 * `WordPressEnvironment` is the real implementation.
 */
interface Environment {

	/**
	 * Order status keys that exist, with the `wc-` prefix (for example `wc-completed`).
	 *
	 * @return string[]
	 */
	public function order_statuses(): array;

	/**
	 * Whether the ID belongs to a published page.
	 *
	 * @param int $page_id Post ID.
	 */
	public function is_published_page( int $page_id ): bool;

	/**
	 * Single-line plain text (same rules as sanitize_text_field()).
	 *
	 * @param string $value Raw value.
	 */
	public function sanitize_text( string $value ): string;

	/**
	 * Multi-line plain text (same rules as sanitize_textarea_field()).
	 *
	 * @param string $value Raw value.
	 */
	public function sanitize_textarea( string $value ): string;

	/**
	 * Merchant-authored HTML limited to what posts may contain (wp_kses_post()).
	 *
	 * @param string $value Raw value.
	 */
	public function sanitize_html( string $value ): string;

	/**
	 * Translated labels of the default return reasons, keyed by their fixed code.
	 *
	 * Codes are the English slugs listed in `Settings::DEFAULT_REASON_CODES`; a
	 * missing code falls back to the English label.
	 *
	 * @return array<string, string>
	 */
	public function default_reason_labels(): array;
}
