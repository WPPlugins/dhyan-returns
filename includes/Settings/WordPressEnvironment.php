<?php
/**
 * WordPress implementation of the settings environment.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Answers Settings' questions with WordPress and WooCommerce functions.
 */
final class WordPressEnvironment implements Environment {

	/**
	 * Order status keys that exist, including statuses added by other plugins.
	 *
	 * @return string[]
	 */
	public function order_statuses(): array {
		return array_map( 'strval', array_keys( wc_get_order_statuses() ) );
	}

	/**
	 * Whether the ID belongs to a published page.
	 *
	 * @param int $page_id Post ID.
	 */
	public function is_published_page( int $page_id ): bool {
		if ( $page_id < 1 ) {
			return false;
		}

		$post = get_post( $page_id );

		return $post instanceof \WP_Post && 'page' === $post->post_type && 'publish' === $post->post_status;
	}

	/**
	 * Single-line plain text.
	 *
	 * @param string $value Raw value.
	 */
	public function sanitize_text( string $value ): string {
		return sanitize_text_field( $value );
	}

	/**
	 * Multi-line plain text.
	 *
	 * @param string $value Raw value.
	 */
	public function sanitize_textarea( string $value ): string {
		return sanitize_textarea_field( $value );
	}

	/**
	 * Merchant-authored HTML (the only place the plugin stores markup).
	 *
	 * @param string $value Raw value.
	 */
	public function sanitize_html( string $value ): string {
		return wp_kses_post( $value );
	}

	/**
	 * Translated labels of the default return reasons.
	 *
	 * @return array<string, string>
	 */
	public function default_reason_labels(): array {
		return array(
			'wrong_size'           => __( 'Wrong size', 'dhyan-returns' ),
			'not_as_described'     => __( 'Not as described', 'dhyan-returns' ),
			'damaged_or_defective' => __( 'Damaged or defective', 'dhyan-returns' ),
			'changed_my_mind'      => __( 'Changed my mind', 'dhyan-returns' ),
			'arrived_too_late'     => __( 'Arrived too late', 'dhyan-returns' ),
			'other'                => __( 'Other', 'dhyan-returns' ),
		);
	}
}
