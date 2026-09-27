( function () {
	'use strict';

	const config = window.LMSCFPFrontEndLogin || {};
	const openers = new WeakMap();

	function focusable( container ) {
		return Array.from(
			container.querySelectorAll(
				'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'
			)
		).filter(
			( element ) => ! element.hidden && element.offsetParent !== null
		);
	}

	function openDialog( trigger ) {
		const dialog = document.getElementById(
			trigger.getAttribute( 'aria-controls' )
		);
		if ( ! dialog ) {
			return;
		}
		openers.set( dialog, trigger );
		if ( typeof dialog.showModal === 'function' ) {
			dialog.showModal();
		} else {
			dialog.setAttribute( 'role', 'dialog' );
			dialog.setAttribute( 'aria-modal', 'true' );
			dialog.setAttribute( 'open', '' );
		}
		const loginField = dialog.querySelector(
			'[data-lmscfp-login-panel] input:not([type="hidden"]):not([disabled])'
		);
		const fields = focusable( dialog );
		( loginField || fields[ 0 ] || dialog ).focus();
	}

	function labelDialog( dialog, view ) {
		const heading =
			view === 'forgot'
				? dialog.dataset.lmscfpForgotHeading
				: dialog.dataset.lmscfpLoginHeading;
		if ( heading ) {
			dialog.setAttribute( 'aria-labelledby', heading );
			dialog.removeAttribute( 'aria-label' );
			return;
		}
		dialog.removeAttribute( 'aria-labelledby' );
		dialog.setAttribute(
			'aria-label',
			dialog.dataset.lmscfpLoginLabel || 'Login'
		);
	}

	function showLoginPanel( dialog ) {
		const loginPanel = dialog.querySelector( '[data-lmscfp-login-panel]' );
		const forgotPanel = dialog.querySelector(
			'[data-lmscfp-forgot-panel]'
		);
		if ( loginPanel ) {
			loginPanel.hidden = false;
		}
		if ( forgotPanel ) {
			forgotPanel.hidden = true;
		}
		labelDialog( dialog, 'login' );
	}

	function closeDialog( dialog ) {
		if ( ! dialog ) {
			return;
		}
		if ( typeof dialog.close === 'function' ) {
			dialog.close();
		} else {
			dialog.removeAttribute( 'open' );
		}
		showLoginPanel( dialog );
		const opener = openers.get( dialog );
		if ( opener && opener.isConnected !== false ) {
			opener.focus();
		}
	}

	document.addEventListener( 'click', ( event ) => {
		const trigger = event.target.closest( '[data-lmscfp-login-open]' );
		if ( trigger ) {
			event.preventDefault();
			openDialog( trigger );
			return;
		}

		const close = event.target.closest( '[data-lmscfp-login-close]' );
		if ( close ) {
			closeDialog( close.closest( '[data-lmscfp-login-dialog]' ) );
			return;
		}

		const forgot = event.target.closest( '[data-lmscfp-show-forgot]' );
		if ( forgot && forgot.closest( '[data-lmscfp-login-dialog]' ) ) {
			event.preventDefault();
			const dialog = forgot.closest( '[data-lmscfp-login-dialog]' );
			dialog.querySelector( '[data-lmscfp-login-panel]' ).hidden = true;
			dialog.querySelector( '[data-lmscfp-forgot-panel]' ).hidden = false;
			labelDialog( dialog, 'forgot' );
			const fields = focusable(
				dialog.querySelector( '[data-lmscfp-forgot-panel]' )
			);
			if ( fields[ 0 ] ) {
				fields[ 0 ].focus();
			}
			return;
		}

		const login = event.target.closest( '[data-lmscfp-show-login]' );
		if ( login && login.closest( '[data-lmscfp-login-dialog]' ) ) {
			event.preventDefault();
			const dialog = login.closest( '[data-lmscfp-login-dialog]' );
			dialog.querySelector( '[data-lmscfp-forgot-panel]' ).hidden = true;
			dialog.querySelector( '[data-lmscfp-login-panel]' ).hidden = false;
			labelDialog( dialog, 'login' );
			const fields = focusable(
				dialog.querySelector( '[data-lmscfp-login-panel]' )
			);
			if ( fields[ 0 ] ) {
				fields[ 0 ].focus();
			}
		}
	} );

	document
		.querySelectorAll( '[data-lmscfp-login-dialog]' )
		.forEach( ( dialog ) => {
			dialog.addEventListener( 'cancel', ( event ) => {
				event.preventDefault();
				closeDialog( dialog );
			} );
			dialog.addEventListener( 'click', ( event ) => {
				if ( event.target === dialog ) {
					closeDialog( dialog );
				}
			} );
			dialog.addEventListener( 'keydown', ( event ) => {
				if (
					event.key === 'Escape' &&
					typeof dialog.showModal !== 'function'
				) {
					event.preventDefault();
					closeDialog( dialog );
					return;
				}
				if ( event.key !== 'Tab' ) {
					return;
				}
				const fields = focusable( dialog );
				if ( ! fields.length ) {
					return;
				}
				const dialogDocument = dialog.ownerDocument || document;
				const first = fields[ 0 ];
				const last = fields[ fields.length - 1 ];
				if (
					event.shiftKey &&
					dialogDocument.activeElement === first
				) {
					event.preventDefault();
					last.focus();
				} else if (
					! event.shiftKey &&
					dialogDocument.activeElement === last
				) {
					event.preventDefault();
					first.focus();
				}
			} );
		} );

	document
		.querySelectorAll( '[data-lmscfp-auth-form]' )
		.forEach( ( form ) => {
			form.addEventListener( 'submit', async ( event ) => {
				if (
					form.dataset.ajax !== 'true' ||
					! config.ajaxEnabled ||
					! window.fetch
				) {
					return;
				}

				const status = form.querySelector(
					'[data-lmscfp-auth-status]'
				);
				const submit = form.querySelector( '[type="submit"]' );
				if ( ! status || ! submit ) {
					return;
				}
				event.preventDefault();

				const original = submit.textContent;
				let completed = false;
				form.setAttribute( 'aria-busy', 'true' );
				submit.disabled = true;
				submit.textContent = config.workingLabel || 'Please wait…';
				status.textContent = '';
				status.className = 'lmscfp-auth-form__status';
				status.setAttribute( 'role', 'status' );
				status.setAttribute( 'aria-live', 'polite' );

				try {
					const response = await fetch( config.ajaxUrl, {
						method: 'POST',
						credentials: 'same-origin',
						body: new FormData( form ),
					} );
					const result = await response.json();
					const data = result && result.data ? result.data : {};
					if ( result.success && data.redirect ) {
						window.location.assign( data.redirect );
						return;
					}

					status.textContent = data.message || config.genericError;
					status.classList.add(
						result.success
							? 'lmscfp-auth-form__status--success'
							: 'lmscfp-auth-form__status--error'
					);
					status.setAttribute(
						'role',
						result.success ? 'status' : 'alert'
					);
					status.setAttribute(
						'aria-live',
						result.success ? 'polite' : 'assertive'
					);
					status.focus();
					if (
						result.success &&
						form.dataset.lmscfpAuthForm !== 'login'
					) {
						completed = true;
						Array.from( form.elements ).forEach( ( field ) => {
							if ( field.type !== 'hidden' ) {
								field.disabled = true;
							}
						} );
					}
				} catch {
					status.textContent =
						config.genericError ||
						'The request could not be completed. Please try again.';
					status.classList.add( 'lmscfp-auth-form__status--error' );
					status.setAttribute( 'role', 'alert' );
					status.setAttribute( 'aria-live', 'assertive' );
					status.focus();
				} finally {
					form.removeAttribute( 'aria-busy' );
					submit.textContent = original;
					if ( ! completed ) {
						submit.disabled = false;
					}
				}
			} );
		} );
} )();
