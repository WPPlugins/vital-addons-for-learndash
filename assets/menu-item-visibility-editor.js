( function ( wp ) {
	'use strict';

	if (
		! wp ||
		! wp.hooks ||
		typeof wp.hooks.addFilter !== 'function' ||
		! wp.compose ||
		typeof wp.compose.createHigherOrderComponent !== 'function' ||
		! wp.element ||
		typeof wp.element.createElement !== 'function' ||
		! wp.components ||
		! wp.blockEditor ||
		! wp.i18n ||
		typeof wp.i18n.__ !== 'function'
	) {
		return;
	}

	const supportedBlocks = [
		'core/navigation-link',
		'core/navigation-submenu',
	];
	const supportedModes = [ 'everyone', 'logged-in', 'logged-out' ];
	const createElement = wp.element.createElement;
	const Fragment = wp.element.Fragment;
	const InspectorControls = wp.blockEditor.InspectorControls;
	const PanelBody = wp.components.PanelBody;
	const SelectControl = wp.components.SelectControl;
	const translate = wp.i18n.__;

	wp.hooks.addFilter(
		'blocks.registerBlockType',
		'lms-crafter-featurepack/menu-visibility-attribute',
		( settings, name ) => {
			if (
				! settings ||
				typeof settings !== 'object' ||
				! supportedBlocks.includes( name )
			) {
				return settings;
			}

			return Object.assign( {}, settings, {
				attributes: Object.assign( {}, settings.attributes, {
					lmscfpVisibility: {
						type: 'string',
						default: 'everyone',
						enum: supportedModes,
					},
				} ),
			} );
		}
	);

	const withVisibilityControl = wp.compose.createHigherOrderComponent(
		( BlockEdit ) => ( props ) => {
			if (
				! props ||
				! supportedBlocks.includes( props.name ) ||
				! props.attributes ||
				typeof props.setAttributes !== 'function'
			) {
				return createElement( BlockEdit, props );
			}

			return createElement(
				Fragment,
				null,
				createElement( BlockEdit, props ),
				createElement(
					InspectorControls,
					null,
					createElement(
						PanelBody,
						{
							title: translate(
								'Vital Addons visibility',
								'vital-addons-for-learndash'
							),
							initialOpen: true,
						},
						createElement( SelectControl, {
							label: translate(
								'Display mode',
								'vital-addons-for-learndash'
							),
							value: supportedModes.includes(
								props.attributes.lmscfpVisibility
							)
								? props.attributes.lmscfpVisibility
								: 'everyone',
							options: [
								{
									label: translate(
										'Everyone',
										'vital-addons-for-learndash'
									),
									value: 'everyone',
								},
								{
									label: translate(
										'Logged-in users',
										'vital-addons-for-learndash'
									),
									value: 'logged-in',
								},
								{
									label: translate(
										'Logged-out users',
										'vital-addons-for-learndash'
									),
									value: 'logged-out',
								},
							],
							onChange: ( value ) =>
								props.setAttributes( {
									lmscfpVisibility: supportedModes.includes(
										value
									)
										? value
										: 'everyone',
								} ),
							help: translate(
								'Hidden submenus also hide every nested item.',
								'vital-addons-for-learndash'
							),
						} )
					)
				)
			);
		},
		'withFeaturePackMenuVisibility'
	);

	wp.hooks.addFilter(
		'editor.BlockEdit',
		'lms-crafter-featurepack/menu-visibility-control',
		withVisibilityControl
	);
} )( window.wp );
