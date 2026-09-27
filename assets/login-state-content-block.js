( function ( blocks, blockEditor, components, element, i18n ) {
	'use strict';

	if (
		! blocks ||
		typeof blocks.registerBlockType !== 'function' ||
		! blockEditor ||
		! blockEditor.InnerBlocks ||
		! blockEditor.InspectorControls ||
		typeof blockEditor.useBlockProps !== 'function' ||
		! components ||
		! components.PanelBody ||
		! components.SelectControl ||
		! element ||
		typeof element.createElement !== 'function' ||
		! i18n ||
		typeof i18n.__ !== 'function'
	) {
		return;
	}

	const el = element.createElement;
	const InnerBlocks = blockEditor.InnerBlocks;
	const InspectorControls = blockEditor.InspectorControls;
	const useBlockProps = blockEditor.useBlockProps;
	const PanelBody = components.PanelBody;
	const SelectControl = components.SelectControl;
	const __ = i18n.__;
	const allowedAudiences = [ 'loggedin', 'loggedout' ];

	function normalizeAudience( value ) {
		return allowedAudiences.indexOf( value ) !== -1 ? value : 'loggedin';
	}

	blocks.registerBlockType( 'lms-crafter-featurepack/login-state-content', {
		apiVersion: 3,
		title: __(
			'Vital Addons Login-State Content',
			'vital-addons-for-learndash'
		),
		description: __(
			'Show nested blocks only to members or only to logged-out visitors.',
			'vital-addons-for-learndash'
		),
		icon: 'visibility',
		category: 'widgets',
		attributes: {
			for: {
				type: 'string',
				default: 'loggedin',
				enum: allowedAudiences,
			},
		},
		supports: {
			html: false,
		},
		edit: function Edit( props ) {
			props = props && typeof props === 'object' ? props : {};
			const attributes =
				props.attributes && typeof props.attributes === 'object'
					? props.attributes
					: {};
			const audience = normalizeAudience( attributes.for );
			const setAttributes =
				typeof props.setAttributes === 'function'
					? props.setAttributes
					: function () {};

			return el(
				'div',
				useBlockProps( {
					className: 'lmscfp-login-state-content-editor',
				} ),
				el(
					InspectorControls,
					null,
					el(
						PanelBody,
						{
							title: __(
								'Audience',
								'vital-addons-for-learndash'
							),
							initialOpen: true,
						},
						el( SelectControl, {
							label: __(
								'Show this content to',
								'vital-addons-for-learndash'
							),
							value: audience,
							options: [
								{
									label: __(
										'Logged-in users',
										'vital-addons-for-learndash'
									),
									value: 'loggedin',
								},
								{
									label: __(
										'Logged-out visitors',
										'vital-addons-for-learndash'
									),
									value: 'loggedout',
								},
							],
							onChange( value ) {
								setAttributes( {
									for: normalizeAudience( value ),
								} );
							},
						} )
					)
				),
				el(
					'strong',
					null,
					audience === 'loggedout'
						? __(
								'Visible to logged-out visitors',
								'vital-addons-for-learndash'
						  )
						: __(
								'Visible to logged-in users',
								'vital-addons-for-learndash'
						  )
				),
				el( InnerBlocks )
			);
		},
		save() {
			return el( InnerBlocks.Content );
		},
	} );
} )(
	window.wp && window.wp.blocks,
	window.wp && window.wp.blockEditor,
	window.wp && window.wp.components,
	window.wp && window.wp.element,
	window.wp && window.wp.i18n
);
