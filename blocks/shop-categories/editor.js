/**
 * Editor preview of the shop category list, rendered by the server.
 *
 * The editor shows the list of the shop page; on a category page the list
 * shows that category's subcategories.
 */
( function ( blocks, element, blockEditor, ServerSideRender ) {
	blocks.registerBlockType( 'witryna/shop-categories', {
		edit( props ) {
			return element.createElement(
				'div',
				blockEditor.useBlockProps(),
				element.createElement( ServerSideRender, { block: 'witryna/shop-categories', attributes: props.attributes } )
			);
		},
		save: () => null,
	} );
} )( window.wp.blocks, window.wp.element, window.wp.blockEditor, window.wp.serverSideRender );
