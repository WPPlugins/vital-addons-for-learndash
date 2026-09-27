( function ( blocks, blockEditor, components, element, i18n ) {
	'use strict';

	const el = element.createElement;
	const InspectorControls = blockEditor.InspectorControls;
	// apiVersion 3 blocks must apply useBlockProps() to their wrapper, or the
	// editor cannot select the block and its Inspector settings stay hidden.
	const useBlockProps =
		typeof blockEditor.useBlockProps === 'function'
			? blockEditor.useBlockProps
			: () => ( {} );
	const PanelBody = components.PanelBody;
	const Placeholder = components.Placeholder;
	const TextControl = components.TextControl;
	const __ = i18n.__;

	blocks.registerBlockType( 'lms-crafter-featurepack/front-end-login', {
		apiVersion: 3,
		title: __(
			'Vital Addons Front End Login',
			'vital-addons-for-learndash'
		),
		description: __(
			'Display the secure Vital Addons login and password-recovery interface.',
			'vital-addons-for-learndash'
		),
		icon: 'lock',
		category: 'widgets',
		supports: { html: false },
		attributes: {
			redirect: { type: 'string', default: '' },
		},
		edit: function Edit( props ) {
			return el(
				'div',
				useBlockProps(),
				el(
					InspectorControls,
					null,
					el(
						PanelBody,
						{
							title: __(
								'Login destination',
								'vital-addons-for-learndash'
							),
						},
						el( TextControl, {
							label: __(
								'Redirect after login (optional)',
								'vital-addons-for-learndash'
							),
							help: __(
								'Use a URL on this WordPress site. External destinations are rejected on the server.',
								'vital-addons-for-learndash'
							),
							value: props.attributes.redirect || '',
							onChange( value ) {
								props.setAttributes( { redirect: value } );
							},
						} )
					)
				),
				el(
					Placeholder,
					{
						icon: 'lock',
						label: __(
							'Vital Addons Front End Login',
							'vital-addons-for-learndash'
						),
					},
					__(
						'The configured login or logged-in state is rendered securely on the front end.',
						'vital-addons-for-learndash'
					)
				)
			);
		},
		save() {
			return null;
		},
	} );
} )(
	window.wp.blocks,
	window.wp.blockEditor,
	window.wp.components,
	window.wp.element,
	window.wp.i18n
);
