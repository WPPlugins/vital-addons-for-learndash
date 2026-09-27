( function ( wp ) {
	'use strict';

	if (
		! wp ||
		! wp.blocks ||
		typeof wp.blocks.registerBlockVariation !== 'function' ||
		! wp.i18n ||
		typeof wp.i18n.__ !== 'function'
	) {
		return;
	}

	const __ = wp.i18n.__;
	const variations = [
		{
			name: 'lmscfp-login-link',
			title: __( 'Vital Addons Log In', 'vital-addons-for-learndash' ),
			description: __(
				'A Navigation link shown with the current WordPress login URL.',
				'vital-addons-for-learndash'
			),
			url: '#lmscfp_log_in_link',
			label: __( 'Log In', 'vital-addons-for-learndash' ),
		},
		{
			name: 'lmscfp-logout-link',
			title: __( 'Vital Addons Log Out', 'vital-addons-for-learndash' ),
			description: __(
				'A nonce-protected WordPress logout link.',
				'vital-addons-for-learndash'
			),
			url: '#lmscfp_log_out_link',
			label: __( 'Log Out', 'vital-addons-for-learndash' ),
		},
		{
			name: 'lmscfp-login-logout-link',
			title: __(
				'Vital Addons Log In / Log Out',
				'vital-addons-for-learndash'
			),
			description: __(
				'Automatically switches its destination and label for the current visitor.',
				'vital-addons-for-learndash'
			),
			url: '#lmscfp_log_in_out_link',
			label: __( 'Log In / Log Out', 'vital-addons-for-learndash' ),
		},
		{
			name: 'lmscfp-register-link',
			title: __( 'Vital Addons Register', 'vital-addons-for-learndash' ),
			description: __(
				'Shown only when WordPress registration is available to the visitor.',
				'vital-addons-for-learndash'
			),
			url: '#lmscfp_register_link',
			label: __( 'Register', 'vital-addons-for-learndash' ),
		},
	];

	variations.forEach( function ( variation ) {
		wp.blocks.registerBlockVariation( 'core/navigation-link', {
			name: variation.name,
			title: variation.title,
			description: variation.description,
			icon: 'admin-users',
			category: 'widgets',
			scope: [ 'inserter' ],
			attributes: {
				kind: 'custom',
				url: variation.url,
				label: variation.label,
			},
			isActive( attributes ) {
				return attributes.url === variation.url;
			},
		} );
	} );
} )( window.wp );
