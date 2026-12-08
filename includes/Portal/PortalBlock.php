<?php
/**
 * The returns portal block.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Portal;

defined( 'ABSPATH' ) || exit;

/**
 * Block `dhyan-returns/portal` (M16): a server-rendered wrapper around the
 * `[dhyan_returns_portal]` shortcode (planning doc 04: "shortcode first; block
 * is a wrapper"). Its metadata is `assets/blocks/portal/block.json`; it renders
 * through Portal::render_portal(), the shortcode's own path, so both show the
 * same portal, mark the page uncacheable and load the same stylesheet.
 *
 * The editor script is one plain JavaScript file (no JSX, no build step): a
 * server-side rendered preview inside `Disabled`, so the forms cannot be used
 * in the editor. The block has no attributes and saves nothing (dynamic).
 */
final class PortalBlock {

	/** Editor script handle. */
	public const EDITOR_SCRIPT = 'dhyan-returns-portal-block-editor';

	/** Folder of block.json, relative to the plugin. */
	public const DIR = 'assets/blocks/portal';

	/**
	 * Action `init`: register the editor script, the editor style and the block.
	 */
	public static function register(): void {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}

		wp_register_script(
			self::EDITOR_SCRIPT,
			DHYAN_RETURNS_URL . self::DIR . '/index.js',
			array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-server-side-render', 'wp-i18n' ),
			DHYAN_RETURNS_VERSION,
			true
		);
		wp_set_script_translations( self::EDITOR_SCRIPT, 'dhyan-returns' );

		// The portal stylesheet, also used by the editor preview (block.json `editorStyle`).
		if ( ! wp_style_is( Portal::STYLE_HANDLE, 'registered' ) ) {
			wp_register_style( Portal::STYLE_HANDLE, Portal::style_url(), array(), DHYAN_RETURNS_VERSION );
		}

		register_block_type(
			DHYAN_RETURNS_PATH . self::DIR,
			array(
				'render_callback' => array( self::class, 'render' ),
			)
		);
	}

	/**
	 * Render callback: the portal (the block has no attributes).
	 *
	 * @param mixed $attributes Block attributes (none).
	 * @param mixed $content    Saved inner content (none: dynamic block).
	 */
	public static function render( $attributes = array(), $content = '' ): string {
		unset( $attributes, $content );

		return Portal::render_portal();
	}
}
