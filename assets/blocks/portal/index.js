/**
 * Editor side of the "Returns portal" block (dhyan-returns/portal).
 *
 * Plain JavaScript on WordPress's own editor packages: no JSX and no build
 * step, so this file is its own source. The block is rendered on the server
 * (the same output as the [dhyan_returns_portal] shortcode); the editor shows
 * that output inside `Disabled`, so its forms cannot be used here. It has no
 * attributes and saves nothing.
 *
 * @package DhyanSoftware\Returns
 */
( function ( wp ) {
	'use strict';

	if ( ! wp || ! wp.blocks || ! wp.element || ! wp.blockEditor || ! wp.components || ! wp.serverSideRender ) {
		return;
	}

	var el = wp.element.createElement;
	var __ = wp.i18n.__;
	var ServerSideRender = wp.serverSideRender;
	var Disabled = wp.components.Disabled;
	var useBlockProps = wp.blockEditor.useBlockProps;

	wp.blocks.registerBlockType( 'dhyan-returns/portal', {
		edit: function () {
			return el(
				'div',
				useBlockProps( { className: 'dhyan-returns-portal-block' } ),
				el(
					'p',
					{ className: 'dhyan-returns-portal-block__note' },
					__( 'Returns portal: customers see this on the page. The preview cannot be used in the editor.', 'dhyan-returns' )
				),
				el(
					Disabled,
					null,
					el( ServerSideRender, { block: 'dhyan-returns/portal' } )
				)
			);
		},
		save: function () {
			return null;
		}
	} );
}( window.wp ) );
