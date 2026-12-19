/**
 * Malvyn Sheet Music Storefront — block editor script.
 *
 * The block is dynamic: the front end is rendered on the server by
 * the same code that powers the [malvyn_sell_ai_sheet_music] shortcode. In the
 * editor we show a simple placeholder so the block is easy to find
 * and place.
 */
( function ( blocks, element ) {
	var el = element.createElement;

	blocks.registerBlockType( 'malvyn-sell-ai-sheet-music/storefront', {
		edit: function () {
			return el(
				'div',
				{
					className: 'mssm-block-placeholder',
					style: {
						border: '1px dashed #3858e9',
						borderRadius: '4px',
						padding: '24px',
						textAlign: 'center',
						color: '#3858e9',
						background: '#f0f4ff'
					}
				},
				el( 'strong', null, 'Malvyn Sheet Music Storefront' ),
				el(
					'p',
					{ style: { margin: '8px 0 0' } },
					'Your storefront appears here on the published page: visitors upload a song recording, pay through your Stripe account, and track and download their finished sheet music on this page.'
				)
			);
		},
		save: function () {
			return null; // Dynamic block: rendered on the server.
		}
	} );
} )( window.wp.blocks, window.wp.element );
