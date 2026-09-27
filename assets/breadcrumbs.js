( function ( blocks, components, element, i18n ) {
	'use strict';

	const el = element.createElement;
	const Placeholder = components.Placeholder;
	const __ = i18n.__;

	blocks.registerBlockType( 'lms-crafter-featurepack/learndash-breadcrumbs', {
		apiVersion: 3,
		title: __(
			'Vital Addons LearnDash Breadcrumbs',
			'vital-addons-for-learndash'
		),
		description: __(
			'Show the current LearnDash course and step hierarchy.',
			'vital-addons-for-learndash'
		),
		icon: 'arrow-right-alt2',
		category: 'widgets',
		supports: {
			html: false,
		},
		edit() {
			return el(
				Placeholder,
				{
					icon: 'arrow-right-alt2',
					label: __(
						'LearnDash Breadcrumbs',
						'vital-addons-for-learndash'
					),
				},
				__(
					'The breadcrumb trail uses the current LearnDash page and the module settings.',
					'vital-addons-for-learndash'
				)
			);
		},
		save() {
			return null;
		},
	} );
} )(
	window.wp.blocks,
	window.wp.components,
	window.wp.element,
	window.wp.i18n
);
