( function ( $, api ) {
	'use strict';

	const property = 'lmscfp_visibility';

	function normalizeMode( value ) {
		return value === 'in' || value === 'out' ? value : '';
	}

	function bindControl( control ) {
		if (
			! control ||
			! control.params ||
			control.params.type !== 'nav_menu_item' ||
			! control.setting
		) {
			return;
		}

		function bindEmbeddedControl() {
			const select = control.container.find(
				'.lmscfp-customizer-nav-visibility'
			);
			if ( ! select.length || select.data( 'lmscfpBound' ) ) {
				return;
			}

			select.data( 'lmscfpBound', true );

			function syncField( settingValue ) {
				const mode =
					settingValue && typeof settingValue === 'object'
						? normalizeMode( settingValue[ property ] )
						: '';
				select.val( mode );
			}

			select.on( 'change.lmscfp', function () {
				const current = control.setting();
				if ( ! current || typeof current !== 'object' ) {
					return;
				}

				const next = $.extend( {}, current );
				next[ property ] = normalizeMode( select.val() );
				control.setting.set( next );
			} );

			control.setting.bind( syncField );
			syncField( control.setting() );
		}

		if ( control.deferred && control.deferred.embedded ) {
			control.deferred.embedded.done( bindEmbeddedControl );
		} else {
			bindEmbeddedControl();
		}
	}

	api.control.each( bindControl );
	api.control.bind( 'add', bindControl );
} )( window.jQuery, window.wp.customize );
