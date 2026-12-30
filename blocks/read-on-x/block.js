( function ( wp ) {
	'use strict';

	if ( ! wp || ! wp.blocks || ! wp.element || ! wp.blockEditor ) {
		return;
	}

	var registerBlockType = wp.blocks.registerBlockType;
	var el = wp.element.createElement;
	var useBlockProps = wp.blockEditor.useBlockProps;
	var TextControl = wp.components.TextControl;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var PanelBody = wp.components.PanelBody;
	var __ = wp.i18n.__;

	var attributes = {
		label: {
			type: 'string',
			default: '',
		},
	};

	function edit( props ) {
		var blockProps = useBlockProps( { className: 'wpxa-crosslink wpxa-crosslink--editor' } );
		var label = props.attributes.label || __( 'Read & Discuss on X', 'radiancelux-article-publisher-for-x' );

		return el(
			'div',
			null,
			el(
				InspectorControls,
				null,
				el(
					PanelBody,
					{ title: __( 'Cross-link', 'radiancelux-article-publisher-for-x' ), initialOpen: true },
					el( TextControl, {
						label: __( 'Label', 'radiancelux-article-publisher-for-x' ),
						value: props.attributes.label,
						onChange: function ( value ) {
							props.setAttributes( { label: value } );
						},
					} )
				)
			),
			el( 'aside', blockProps, el( 'span', { className: 'wpxa-crosslink__link' }, label ) )
		);
	}

	function save() {
		return null;
	}

	var primarySettings = {
		apiVersion: 3,
		title: __( 'Read on X', 'radiancelux-article-publisher-for-x' ),
		description: __( 'Link to the published X Article for this post.', 'radiancelux-article-publisher-for-x' ),
		icon: 'share',
		category: 'widgets',
		attributes: attributes,
		edit: edit,
		save: save,
	};

	registerBlockType( 'radiancelux-article-publisher-for-x/read-on-x', primarySettings );

	// Legacy names: editable in the block editor, hidden from the inserter.
	var legacySettings = Object.assign( {}, primarySettings, {
		supports: {
			inserter: false,
		},
	} );

	registerBlockType( 'x-articles-publisher/read-on-x', legacySettings );
	registerBlockType( 'wp-x-articles/read-on-x', legacySettings );
} )( window.wp );
