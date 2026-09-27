( function ( blocks, blockEditor, components, element, i18n ) {
	'use strict';

	const el = element.createElement;
	const InspectorControls = blockEditor.InspectorControls;
	const PanelBody = components.PanelBody;
	const Placeholder = components.Placeholder;
	const TextControl = components.TextControl;
	const ToggleControl = components.ToggleControl;
	const __ = i18n.__;
	const config = window.lmscfpResumeLearningBlockConfig || {};
	// Until a block sets its own value it follows the module setting, which
	// wp_localize_script() delivers as the string "1" or "0".
	const defaultShowTitle =
		config.showTitle !== '0' && config.showTitle !== '';

	blocks.registerBlockType( 'lms-crafter-featurepack/resume-learning', {
		apiVersion: 3,
		title: __(
			'Vital Addons Resume Learning',
			'vital-addons-for-learndash'
		),
		description: __(
			'Return the signed-in learner to their last accessible LearnDash step.',
			'vital-addons-for-learndash'
		),
		icon: 'controls-repeat',
		category: 'widgets',
		supports: { html: false },
		attributes: {
			courseId: { type: 'integer', default: 0 },
			showTitle: { type: 'boolean' },
		},
		edit( props ) {
			return el(
				element.Fragment,
				null,
				el(
					InspectorControls,
					null,
					el(
						PanelBody,
						{
							title: __(
								'Resume Learning',
								'vital-addons-for-learndash'
							),
						},
						el( TextControl, {
							label: __(
								'Course ID (optional)',
								'vital-addons-for-learndash'
							),
							type: 'number',
							min: 0,
							value: props.attributes.courseId || '',
							onChange( value ) {
								props.setAttributes( {
									courseId: Math.max(
										0,
										parseInt( value, 10 ) || 0
									),
								} );
							},
						} ),
						el( ToggleControl, {
							label: __(
								'Show destination title',
								'vital-addons-for-learndash'
							),
							checked:
								typeof props.attributes.showTitle === 'boolean'
									? props.attributes.showTitle
									: defaultShowTitle,
							onChange( value ) {
								props.setAttributes( { showTitle: value } );
							},
						} )
					)
				),
				el(
					Placeholder,
					{
						icon: 'controls-repeat',
						label: __(
							'Resume Learning',
							'vital-addons-for-learndash'
						),
					},
					props.attributes.courseId
						? __(
								'Course-specific resume button',
								'vital-addons-for-learndash'
						  )
						: __(
								'Global resume button',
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
