( function ( wp ) {
	var el = wp.element.createElement, TextControl = wp.components.TextControl, bp = wp.blockEditor;
	wp.blocks.registerBlockType( 'gnakrypay/payer', {
		edit: function ( p ) {
			return el( 'div', bp.useBlockProps(),
				el( TextControl, { label: 'Montant (GNF)', value: p.attributes.amount, onChange: function ( v ) { p.setAttributes( { amount: v } ); } } ),
				el( TextControl, { label: 'Texte du bouton', value: p.attributes.label, onChange: function ( v ) { p.setAttributes( { label: v } ); } } ) );
		},
		save: function () { return null; }
	} );
} )( window.wp );
