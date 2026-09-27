( function ( windowValue ) {
	'use strict';

	const wp = windowValue && windowValue.wp;
	if (
		! wp ||
		! wp.blocks ||
		! wp.blockEditor ||
		! wp.components ||
		! wp.element ||
		! wp.i18n ||
		typeof wp.blocks.registerBlockType !== 'function' ||
		typeof wp.blockEditor.useBlockProps !== 'function' ||
		typeof wp.element.createElement !== 'function' ||
		typeof wp.i18n.__ !== 'function' ||
		! wp.blockEditor.InspectorControls ||
		! wp.components.PanelBody ||
		! wp.components.TextControl ||
		! wp.components.ToggleControl ||
		! wp.components.SelectControl
	) {
		return;
	}

	const blocks = wp.blocks;
	const blockEditor = wp.blockEditor;
	const components = wp.components;
	const element = wp.element;
	const i18n = wp.i18n;
	const rawConfig = windowValue.lmscfpCertificateBlockConfig;
	const config = rawConfig && typeof rawConfig === 'object' ? rawConfig : {};
	const el = element.createElement;
	const InspectorControls = blockEditor.InspectorControls;
	const useBlockProps = blockEditor.useBlockProps;
	const PanelBody = components.PanelBody;
	const TextControl = components.TextControl;
	const ToggleControl = components.ToggleControl;
	const SelectControl = components.SelectControl;
	const __ = i18n.__;
	// wp_localize_script() turns top-level booleans into strings: true
	// arrives as "1" and false as "". Accept both forms so a type that is off
	// in the module settings is also off by default in the editor.
	function configBoolean( value, fallback ) {
		if ( typeof value === 'boolean' ) {
			return value;
		}
		if ( value === '1' || value === 1 || value === 'true' ) {
			return true;
		}
		if (
			value === '' ||
			value === '0' ||
			value === 0 ||
			value === 'false'
		) {
			return false;
		}
		return fallback;
	}
	const defaultShowCourses = configBoolean( config.showCourses, true );
	const defaultShowQuizzes = configBoolean( config.showQuizzes, true );
	const defaultShowGroups = configBoolean( config.showGroups, true );
	const defaultOrderBy = [ 'date_earned', 'title' ].includes( config.orderBy )
		? config.orderBy
		: 'date_earned';
	const defaultOrder = [ 'ASC', 'DESC' ].includes( config.order )
		? config.order
		: 'DESC';

	function booleanAttribute( attributes, key, fallback ) {
		return attributes && typeof attributes[ key ] === 'boolean'
			? attributes[ key ]
			: fallback;
	}

	function choiceAttribute( attributes, key, allowed, fallback ) {
		return attributes && allowed.includes( attributes[ key ] )
			? attributes[ key ]
			: fallback;
	}

	blocks.registerBlockType( 'lms-crafter-featurepack/earned-certificates', {
		apiVersion: 3,
		title: __( 'Earned Certificates', 'vital-addons-for-learndash' ),
		description: __(
			'Display the current learner’s earned LearnDash certificates.',
			'vital-addons-for-learndash'
		),
		icon: 'awards',
		category: 'widgets',
		supports: { html: false },
		attributes: {
			heading: { type: 'string', default: '' },
			showCourses: { type: 'boolean', default: defaultShowCourses },
			showQuizzes: { type: 'boolean', default: defaultShowQuizzes },
			showGroups: { type: 'boolean', default: defaultShowGroups },
			orderBy: { type: 'string', default: defaultOrderBy },
			order: { type: 'string', default: defaultOrder },
		},
		edit: function Edit( props ) {
			props = props && typeof props === 'object' ? props : {};
			const attributes =
				props.attributes && typeof props.attributes === 'object'
					? props.attributes
					: {};
			const setAttributes =
				typeof props.setAttributes === 'function'
					? props.setAttributes
					: function () {};
			const heading =
				typeof attributes.heading === 'string'
					? attributes.heading
					: '';
			const showCourses = booleanAttribute(
				attributes,
				'showCourses',
				defaultShowCourses
			);
			const showQuizzes = booleanAttribute(
				attributes,
				'showQuizzes',
				defaultShowQuizzes
			);
			const showGroups = booleanAttribute(
				attributes,
				'showGroups',
				defaultShowGroups
			);
			const orderBy = choiceAttribute(
				attributes,
				'orderBy',
				[ 'date_earned', 'title' ],
				defaultOrderBy
			);
			const order = choiceAttribute(
				attributes,
				'order',
				[ 'ASC', 'DESC' ],
				defaultOrder
			);
			return el(
				'div',
				useBlockProps( {
					className: 'lmscfp-certificate-list-editor',
				} ),
				el(
					InspectorControls,
					null,
					el(
						PanelBody,
						{
							title: __(
								'Certificate list',
								'vital-addons-for-learndash'
							),
							initialOpen: true,
						},
						el( TextControl, {
							label: __(
								'Heading',
								'vital-addons-for-learndash'
							),
							value: heading,
							onChange( value ) {
								setAttributes( {
									heading:
										typeof value === 'string' ? value : '',
								} );
							},
						} ),
						el( ToggleControl, {
							label: __(
								'Course certificates',
								'vital-addons-for-learndash'
							),
							checked: showCourses,
							onChange( value ) {
								setAttributes( {
									showCourses:
										typeof value === 'boolean'
											? value
											: defaultShowCourses,
								} );
							},
						} ),
						el( ToggleControl, {
							label: __(
								'Quiz certificates',
								'vital-addons-for-learndash'
							),
							checked: showQuizzes,
							onChange( value ) {
								setAttributes( {
									showQuizzes:
										typeof value === 'boolean'
											? value
											: defaultShowQuizzes,
								} );
							},
						} ),
						el( ToggleControl, {
							label: __(
								'Group certificates',
								'vital-addons-for-learndash'
							),
							checked: showGroups,
							onChange( value ) {
								setAttributes( {
									showGroups:
										typeof value === 'boolean'
											? value
											: defaultShowGroups,
								} );
							},
						} ),
						el( SelectControl, {
							label: __(
								'Order by',
								'vital-addons-for-learndash'
							),
							value: orderBy,
							options: [
								{
									label: __(
										'Date earned',
										'vital-addons-for-learndash'
									),
									value: 'date_earned',
								},
								{
									label: __(
										'Title',
										'vital-addons-for-learndash'
									),
									value: 'title',
								},
							],
							onChange( value ) {
								setAttributes( {
									orderBy: [
										'date_earned',
										'title',
									].includes( value )
										? value
										: defaultOrderBy,
								} );
							},
						} ),
						el( SelectControl, {
							label: __( 'Order', 'vital-addons-for-learndash' ),
							value: order,
							options: [
								{
									label: __(
										'Newest or Z–A first',
										'vital-addons-for-learndash'
									),
									value: 'DESC',
								},
								{
									label: __(
										'Oldest or A–Z first',
										'vital-addons-for-learndash'
									),
									value: 'ASC',
								},
							],
							onChange( value ) {
								setAttributes( {
									order: [ 'ASC', 'DESC' ].includes( value )
										? value
										: defaultOrder,
								} );
							},
						} )
					)
				),
				el(
					'strong',
					null,
					heading ||
						__(
							'Earned Certificates',
							'vital-addons-for-learndash'
						)
				),
				el(
					'p',
					null,
					__(
						'The current learner’s earned certificates are rendered securely on the front end.',
						'vital-addons-for-learndash'
					)
				)
			);
		},
		save() {
			return null;
		},
	} );
} )( window );
