( function () {
	'use strict';

	const root = document.getElementById( 'lmscfp-app' );
	if ( ! root ) {
		return;
	}

	root.classList.add( 'lmscfp-js' );

	// Keep the product header first without removing any plugin's notice hooks.
	const noticePanel = root.querySelector( '[data-lmscfp-site-notices]' );
	const noticeList = root.querySelector( '[data-lmscfp-site-notice-list]' );
	const pageNotices = root.querySelector( '[data-lmscfp-page-notices]' );
	const noticeCount = root.querySelector( '[data-lmscfp-notice-count]' );
	const adminContent = root.closest( '#wpbody-content' );
	if ( noticePanel && noticeList && pageNotices && adminContent ) {
		const collectNotices = () => {
			adminContent
				.querySelectorAll( '.notice, .updated, .error, .update-nag' )
				.forEach( ( notice ) => {
					// Only collect page-level notices, never messages inside a form,
					// module, dialog or an unrelated plugin's nested interface.
					if (
						notice.parentElement !== adminContent &&
						notice.parentElement !== root
					) {
						return;
					}
					notice.classList.add( 'inline' );
					const owned = notice.matches(
						'.lmscfp-notice, .lmscfp-email-sandbox-notice'
					);
					( owned ? pageNotices : noticeList ).appendChild( notice );
				} );
			pageNotices.querySelectorAll( '.notice' ).forEach( ( notice ) => {
				notice.classList.add( 'inline' );
			} );
			const count = noticeList.children.length;
			noticePanel.hidden = count === 0;
			if ( noticeCount ) {
				noticeCount.textContent = count ? `(${ count })` : '';
			}
		};
		collectNotices();
		// WordPress and other plugins can insert notices after page load.
		const noticeObserver = new window.MutationObserver( collectNotices );
		[ adminContent, root, noticeList ].forEach( ( container ) => {
			noticeObserver.observe( container, { childList: true } );
		} );
	}

	const designForm = root.querySelector( '[data-design-form]' );
	if ( designForm ) {
		const designInputs = Array.from(
			designForm.querySelectorAll( '[data-design-input]' )
		);
		const designBaseline = new Map(
			designInputs.map( ( field ) => [ field, field.value ] )
		);
		const defaults = JSON.parse(
			designForm.dataset.designDefaults || '{}'
		);
		const designSavebar = designForm.querySelector(
			'.lmscfp-design-savebar'
		);
		const designCount = designForm.querySelector(
			'[data-design-change-count]'
		);
		const preview = designForm.querySelector(
			'[data-design-preview-root]'
		);
		const designWarnings = designForm.querySelector(
			'[data-design-warnings]'
		);

		const designValues = () =>
			Object.fromEntries(
				designInputs.map( ( field ) => [
					field.closest( '[data-design-key]' ).dataset.designKey,
					field.value,
				] )
			);

		function colorLuminance( hex ) {
			const channels = hex
				.replace( '#', '' )
				.match( /.{2}/g )
				.map( ( part ) => parseInt( part, 16 ) / 255 )
				.map( ( value ) =>
					value <= 0.04045
						? value / 12.92
						: Math.pow( ( value + 0.055 ) / 1.055, 2.4 )
				);
			return (
				0.2126 * channels[ 0 ] +
				0.7152 * channels[ 1 ] +
				0.0722 * channels[ 2 ]
			);
		}

		function contrastRatio( first, second ) {
			const firstLuminance = colorLuminance( first );
			const secondLuminance = colorLuminance( second );
			return (
				( Math.max( firstLuminance, secondLuminance ) + 0.05 ) /
				( Math.min( firstLuminance, secondLuminance ) + 0.05 )
			);
		}

		function mixColor( first, second, firstWeight ) {
			const parse = ( hex ) =>
				hex
					.replace( '#', '' )
					.match( /.{2}/g )
					.map( ( part ) => parseInt( part, 16 ) );
			const firstRgb = parse( first );
			const secondRgb = parse( second );
			// Keep the products integral until division for PHP half-up parity.
			return `#${ firstRgb
				.map( ( channel, index ) =>
					Math.round(
						( channel * firstWeight +
							secondRgb[ index ] * ( 100 - firstWeight ) ) /
							100
					)
						.toString( 16 )
						.padStart( 2, '0' )
				)
				.join( '' ) }`;
		}

		// Mirror FrontendAppearance so the same colors reach the live preview.
		function contrastEndpoint( hex ) {
			return contrastRatio( hex, '#ffffff' ) >=
				contrastRatio( hex, '#000000' )
				? '#ffffff'
				: '#000000';
		}

		function contrastText( hex ) {
			return contrastRatio( hex, '#111827' ) >= 4.5
				? '#111827'
				: contrastEndpoint( hex );
		}

		function softSurface( surface, accent, colors ) {
			for ( let weight = 8; weight > 0; weight -= 2 ) {
				const soft = mixColor( accent, surface, weight );
				if (
					colors.every(
						( color ) => contrastRatio( color, soft ) >= 4.5
					)
				) {
					return soft;
				}
			}
			return surface;
		}

		function darkenColor( hex, percent ) {
			return mixColor( hex, '#000000', 100 - percent );
		}

		// Mirrors FrontendAppearance::action_hover(): darken, but keep the button
		// text readable on hover by moving away from the text color if needed.
		function actionHover( background, text ) {
			const darkened = darkenColor( background, 18 );
			if ( contrastRatio( text, darkened ) >= 4.5 ) {
				return darkened;
			}
			const target = contrastEndpoint( text );
			for ( let weight = 95; weight >= 0; weight -= 5 ) {
				const candidate = mixColor( background, target, weight );
				if ( contrastRatio( text, candidate ) >= 4.5 ) {
					return candidate;
				}
			}
			return background;
		}

		function ensureContrast( foreground, background, minimum ) {
			if ( contrastRatio( foreground, background ) >= minimum ) {
				return foreground;
			}
			const target = contrastEndpoint( background );
			for ( let weight = 95; weight >= 0; weight -= 5 ) {
				const candidate = mixColor( foreground, target, weight );
				if ( contrastRatio( candidate, background ) >= minimum ) {
					return candidate;
				}
			}
			return target;
		}

		function refreshDesign() {
			const values = designValues();
			let changes = 0;
			designInputs.forEach( ( field ) => {
				if ( field.value !== designBaseline.get( field ) ) {
					changes += 1;
				}
				if ( field.type === 'color' && field.nextElementSibling ) {
					field.nextElementSibling.textContent =
						field.value.toUpperCase();
				}
			} );
			designSavebar.dataset.dirty = changes ? 'true' : 'false';
			designCount.textContent = designForm.dataset.designNoChanges;
			if ( changes === 1 ) {
				designCount.textContent = designForm.dataset.designOneChange;
			} else if ( changes > 1 ) {
				designCount.textContent =
					designForm.dataset.designManyChanges.replace(
						'%d',
						changes
					);
			}

			designForm
				.querySelectorAll( '[data-show-if-key]' )
				.forEach( ( field ) => {
					field.hidden =
						values[ field.dataset.showIfKey ] !==
						field.dataset.showIfValue;
				} );

			preview.className = [
				'lmscfp-design-preview',
				'lmscfp-appearance',
				`lmscfp-appearance--${ values.preset }`,
				`lmscfp-appearance--font-${ values.font }`,
				`lmscfp-appearance--body-${ values.body_size }`,
				`lmscfp-appearance--heading-${ values.heading_size }`,
				`lmscfp-appearance--button-${ values.button_size }`,
				`lmscfp-appearance--body-weight-${ values.body_weight }`,
				`lmscfp-appearance--heading-weight-${ values.heading_weight }`,
				`lmscfp-appearance--button-weight-${ values.button_weight }`,
				`lmscfp-appearance--line-${ values.line_height }`,
				`lmscfp-appearance--radius-${ values.component_radius }`,
				`lmscfp-appearance--button-radius-${ values.button_radius }`,
				`lmscfp-appearance--spacing-${ values.spacing }`,
				`lmscfp-appearance--shadow-${ values.shadow }`,
				`lmscfp-appearance--button-style-${ values.button_style }`,
				`lmscfp-appearance--notice-style-${ values.notice_style }`,
			].join( ' ' );
			preview.removeAttribute( 'style' );
			if ( values.preset === 'custom' ) {
				const effectiveAccent = ensureContrast(
					values.accent_color,
					values.surface_color,
					4.5
				);
				const effectiveAction = ensureContrast(
					values.action_color,
					values.surface_color,
					4.5
				);
				const linkHover = ensureContrast(
					darkenColor( effectiveAccent, 18 ),
					values.surface_color,
					4.5
				);
				const text = ensureContrast(
					values.text_color,
					values.surface_color,
					4.5
				);
				const muted = ensureContrast(
					values.muted_text_color,
					values.surface_color,
					4.5
				);
				const actionText = contrastText( values.action_color );
				const colors = {
					accent: effectiveAccent,
					'accent-dark': linkHover,
					action: values.action_color,
					'action-contrast': effectiveAction,
					'action-hover': actionHover(
						values.action_color,
						actionText
					),
					'action-text': actionText,
					text,
					muted,
					surface: values.surface_color,
					soft: softSurface( values.surface_color, effectiveAccent, [
						text,
						muted,
						effectiveAccent,
						linkHover,
						effectiveAction,
					] ),
					border: ensureContrast(
						values.border_color,
						values.surface_color,
						3
					),
				};
				Object.entries( colors ).forEach( ( [ name, color ] ) =>
					preview.style.setProperty( '--lmscfp-ui-' + name, color )
				);
			}

			designWarnings.replaceChildren();
			if ( values.preset === 'custom' ) {
				[
					[ 'accent_color', values.accent_color, 4.5 ],
					[ 'action_color', values.action_color, 4.5 ],
					[ 'text_color', values.text_color, 4.5 ],
					[ 'muted_text_color', values.muted_text_color, 4.5 ],
					[ 'border_color', values.border_color, 3 ],
				].forEach( ( [ key, color, minimum ] ) => {
					if (
						contrastRatio( color, values.surface_color ) >= minimum
					) {
						return;
					}
					const label = designForm
						.querySelector( `[data-design-key="${ key }"] label` )
						.textContent.trim();
					const warning = document.createElement( 'p' );
					warning.textContent =
						designForm.dataset.designContrastWarning.replace(
							'%s',
							label
						);
					designWarnings.appendChild( warning );
				} );
			}
		}

		designInputs.forEach( ( field ) => {
			field.addEventListener( 'input', refreshDesign );
			field.addEventListener( 'change', refreshDesign );
		} );
		designForm
			.querySelectorAll( '[data-design-reset-section]' )
			.forEach( ( button ) => {
				button.addEventListener( 'click', () => {
					button
						.closest( '[data-design-section]' )
						.querySelectorAll( '[data-design-input]' )
						.forEach( ( field ) => {
							field.value =
								defaults[
									field.closest(
										'[data-design-key]'
									).dataset.designKey
								];
						} );
					refreshDesign();
				} );
			} );
		designForm
			.querySelector( '[data-design-reset-all]' )
			.addEventListener( 'click', () => {
				designInputs.forEach( ( field ) => {
					field.value =
						defaults[
							field.closest(
								'[data-design-key]'
							).dataset.designKey
						];
				} );
				refreshDesign();
			} );
		designForm.addEventListener( 'reset', () =>
			window.setTimeout( refreshDesign, 0 )
		);
		designForm
			.querySelectorAll( '[data-preview-width]' )
			.forEach( ( button ) => {
				button.addEventListener( 'click', () => {
					designForm.querySelector(
						'[data-preview-stage]'
					).dataset.previewWidthState = button.dataset.previewWidth;
					designForm
						.querySelectorAll( '[data-preview-width]' )
						.forEach( ( option ) =>
							option.setAttribute(
								'aria-pressed',
								option === button ? 'true' : 'false'
							)
						);
				} );
			} );
		refreshDesign();
		return;
	}

	const form = root.querySelector( '.lmscfp-form' );
	// Add-on (extension) tabs render inside the same app shell without the
	// module form; there is nothing below to wire up on those screens.
	if ( ! form ) {
		return;
	}

	// Pressing Enter in a text field (the module search box, a settings field,
	// or the Bulk Course Access ID list) must not submit the whole page: that
	// would save every staged change and skip the Apply/Cancel and Undo steps.
	// Only the explicit "Save changes" button saves.
	form.addEventListener( 'keydown', ( event ) => {
		if ( event.key !== 'Enter' || event.isComposing ) {
			return;
		}
		const target = event.target;
		const nonTextTypes = [
			'button',
			'checkbox',
			'color',
			'file',
			'image',
			'radio',
			'range',
			'reset',
			'submit',
		];
		if (
			target &&
			target.tagName === 'INPUT' &&
			! nonTextTypes.includes( target.type )
		) {
			event.preventDefault();
		}
	} );

	const cards = Array.from( root.querySelectorAll( '[data-module-card]' ) );
	const search = root.querySelector( '#lmscfp-search' );
	const categoryFilter = root.querySelector( '[data-category-filter]' );
	const empty = root.querySelector( '#lmscfp-empty' );
	const savebar = root.querySelector( '.lmscfp-savebar' );
	const changeCount = root.querySelector( '#lmscfp-change-count' );
	const undo = root.querySelector( '#lmscfp-undo' );
	const tracked = Array.from(
		form.querySelectorAll(
			'[name^="modules["], [data-global-setting="true"]'
		)
	);
	let activeCategory = categoryFilter ? categoryFilter.value : 'all';

	const valueOf = ( field ) =>
		field.type === 'checkbox' ? field.checked : field.value;
	const baseline = new Map(
		tracked.map( ( field ) => [ field, valueOf( field ) ] )
	);

	function updateFilters() {
		const query = search.value.trim().toLowerCase();
		let visible = 0;

		cards.forEach( ( card ) => {
			const categoryMatch =
				activeCategory === 'all' ||
				card.dataset.category === activeCategory;
			const searchMatch =
				! query || card.dataset.search.includes( query );
			const show = categoryMatch && searchMatch;

			card.hidden = ! show;
			if ( show ) {
				visible += 1;
			}
		} );

		empty.hidden = visible !== 0;
	}

	if ( categoryFilter ) {
		categoryFilter.addEventListener( 'change', () => {
			activeCategory = categoryFilter.value;
			updateFilters();
		} );
	}

	search.addEventListener( 'input', updateFilters );

	function updateCardState( field ) {
		if (
			field.type !== 'checkbox' ||
			field.disabled ||
			! field.name.endsWith( '[enabled]' )
		) {
			return;
		}

		const card = field.closest( '[data-module-card]' );
		// An enabled but unavailable module remains switchable. An edit or
		// form reset cannot resolve a server-side conflict or dependency.
		if ( card.dataset.state === 'unavailable' ) {
			return;
		}
		const required = Array.from(
			card.querySelectorAll( '[data-required="true"]' )
		);
		const settings = Array.from(
			card.querySelectorAll( '[data-setting-field="true"]' )
		);
		const hasValue = ( input ) =>
			input.type === 'checkbox'
				? input.checked
				: Boolean( input.value.trim() );
		const incomplete =
			card.dataset.forceNeedsSetup === 'true' ||
			( card.dataset.setupRequirement === 'any'
				? settings.every( ( input ) => ! hasValue( input ) )
				: required.some( ( input ) => ! hasValue( input ) ) );
		let nextState = 'inactive';
		if ( field.checked ) {
			nextState = incomplete ? 'needs-setup' : 'active';
		}
		const badge = card.querySelector( '.lmscfp-state' );
		let stateLabelKey = 'stateInactive';
		if ( nextState === 'needs-setup' ) {
			stateLabelKey = 'stateNeedsSetup';
		} else if ( nextState === 'active' ) {
			stateLabelKey = 'stateActive';
		}

		card.dataset.state = nextState;
		badge.className = `screen-reader-text lmscfp-state lmscfp-state--${ nextState }`;
		badge.textContent = root.dataset[ stateLabelKey ];
	}

	function updateDirtyState() {
		let changes = 0;
		tracked.forEach( ( field ) => {
			if ( valueOf( field ) !== baseline.get( field ) ) {
				changes += 1;
			}
		} );

		savebar.dataset.dirty = changes ? 'true' : 'false';
		let changeMessage = root.dataset.noChanges;
		if ( changes === 1 ) {
			changeMessage = root.dataset.unsavedOne;
		} else if ( changes > 1 ) {
			changeMessage = root.dataset.unsavedMany.replace( '%d', changes );
		}
		changeCount.textContent = changeMessage;
	}

	tracked.forEach( ( field ) => {
		field.addEventListener( 'change', () => {
			updateCardState( field );
			updateDirtyState();
			updateFilters();
		} );
		field.addEventListener( 'input', () => {
			// Global settings (such as "Delete data on uninstall") live outside
			// any module card.
			const card = field.closest( '[data-module-card]' );
			const toggle = card
				? card.querySelector( '[data-module-toggle="true"]' )
				: null;
			if ( toggle ) {
				updateCardState( toggle );
			}
			updateDirtyState();
			updateFilters();
		} );
	} );

	undo.addEventListener( 'click', () => {
		window.setTimeout( () => {
			// The form reset also returns the category dropdown to "All
			// categories"; keep the active filter in step with it.
			if ( categoryFilter ) {
				activeCategory = categoryFilter.value;
			}
			cards.forEach( ( card ) => {
				const toggle = card.querySelector(
					'[data-module-toggle="true"]'
				);
				if ( toggle ) {
					updateCardState( toggle );
				}
			} );
			updateDirtyState();
			updateFilters();
		}, 0 );
	} );

	const resourceMenus = Array.from(
		root.querySelectorAll( '.lmscfp-resource-menu' )
	);
	resourceMenus.forEach( ( menu ) => {
		menu.addEventListener( 'toggle', () => {
			if ( ! menu.open ) {
				return;
			}

			resourceMenus.forEach( ( sibling ) => {
				if ( sibling !== menu ) {
					sibling.open = false;
				}
			} );
		} );
	} );

	document.addEventListener( 'click', ( event ) => {
		resourceMenus.forEach( ( menu ) => {
			if ( menu.open && ! menu.contains( event.target ) ) {
				menu.open = false;
			}
		} );
	} );

	document.addEventListener( 'keydown', ( event ) => {
		if ( event.key === 'Escape' ) {
			resourceMenus.forEach( ( menu ) => {
				const restoreFocus =
					menu.open &&
					menu.contains( menu.ownerDocument.activeElement );
				menu.open = false;
				if ( restoreFocus ) {
					const summary = menu.querySelector( 'summary' );
					if ( summary ) {
						summary.focus();
					}
				}
			} );
		}
	} );

	const dialogState = new WeakMap();
	const dialogOpener = new WeakMap();

	function settingFields( dialog ) {
		return Array.from(
			dialog.querySelectorAll( '[data-setting-field="true"]' )
		);
	}

	function refreshConditionalSettings( dialog ) {
		dialog
			.querySelectorAll( '[data-setting-conditional="true"]' )
			.forEach( ( row ) => {
				const controller = document.getElementById(
					row.dataset.showIfField
				);
				if ( ! controller ) {
					row.hidden = false;
					return;
				}

				let current = controller.value;
				if ( controller.type === 'checkbox' ) {
					current = controller.checked ? '1' : '0';
				}
				row.hidden = current !== row.dataset.showIfValue;
			} );
	}

	function captureDialogState( dialog ) {
		dialogState.set(
			dialog,
			new Map(
				settingFields( dialog ).map( ( field ) => [
					field,
					valueOf( field ),
				] )
			)
		);
	}

	function refreshDialogCard( dialog ) {
		const card = dialog.closest( '[data-module-card]' );
		const toggle = card.querySelector( '[data-module-toggle="true"]' );
		updateCardState( toggle );
		updateDirtyState();
		updateFilters();
	}

	function restoreDialogState( dialog ) {
		const snapshot = dialogState.get( dialog );
		if ( ! snapshot ) {
			return;
		}

		snapshot.forEach( ( value, field ) => {
			if ( field.type === 'checkbox' ) {
				field.checked = Boolean( value );
			} else {
				field.value = value;
			}
		} );
		refreshDialogCard( dialog );
	}

	function finishDialogClose( dialog ) {
		document.body.classList.remove( 'lmscfp-modal-open' );
		const opener = dialogOpener.get( dialog );
		if ( opener ) {
			opener.focus();
		}
	}

	function closeSettings( dialog, applyChanges ) {
		if ( ! applyChanges ) {
			restoreDialogState( dialog );
		} else {
			refreshDialogCard( dialog );
		}

		if ( typeof dialog.close === 'function' ) {
			dialog.close();
		} else {
			dialog.removeAttribute( 'open' );
			dialog.classList.remove( 'lmscfp-settings-dialog--fallback' );
			finishDialogClose( dialog );
		}
	}

	root.querySelectorAll( '[data-settings-dialog]' ).forEach( ( dialog ) => {
		settingFields( dialog ).forEach( ( field ) => {
			field.addEventListener( 'change', () =>
				refreshConditionalSettings( dialog )
			);
		} );
		refreshConditionalSettings( dialog );
		dialog.addEventListener( 'close', () => finishDialogClose( dialog ) );
		dialog.addEventListener( 'cancel', ( event ) => {
			event.preventDefault();
			closeSettings( dialog, false );
		} );
		dialog.addEventListener( 'click', ( event ) => {
			if ( event.target === dialog ) {
				closeSettings( dialog, false );
			}
		} );
		dialog
			.querySelectorAll( '[data-settings-cancel]' )
			.forEach( ( button ) => {
				button.addEventListener( 'click', () =>
					closeSettings( dialog, false )
				);
			} );
		dialog
			.querySelector( '[data-settings-apply]' )
			.addEventListener( 'click', () => {
				closeSettings( dialog, true );
			} );
	} );

	root.querySelectorAll( '[data-settings-open]' ).forEach( ( trigger ) => {
		trigger.addEventListener( 'click', () => {
			const dialog = document.getElementById(
				trigger.getAttribute( 'aria-controls' )
			);
			if ( ! dialog ) {
				return;
			}

			captureDialogState( dialog );
			refreshConditionalSettings( dialog );
			dialogOpener.set( dialog, trigger );
			document.body.classList.add( 'lmscfp-modal-open' );
			if ( typeof dialog.showModal === 'function' ) {
				dialog.showModal();
			} else {
				dialog.setAttribute( 'open', '' );
				dialog.classList.add( 'lmscfp-settings-dialog--fallback' );
			}

			window.setTimeout( () => {
				const firstField =
					settingFields( dialog )[ 0 ] ||
					dialog.querySelector( '[data-settings-apply]' );
				firstField.focus();
			}, 0 );
		} );
	} );

	function closeDetails( dialog ) {
		if ( typeof dialog.close === 'function' ) {
			dialog.close();
		} else {
			dialog.removeAttribute( 'open' );
			dialog.classList.remove( 'lmscfp-settings-dialog--fallback' );
			finishDialogClose( dialog );
		}
	}

	root.querySelectorAll( '[data-details-dialog]' ).forEach( ( dialog ) => {
		dialog.addEventListener( 'close', () => finishDialogClose( dialog ) );
		dialog.addEventListener( 'cancel', ( event ) => {
			event.preventDefault();
			closeDetails( dialog );
		} );
		dialog.addEventListener( 'click', ( event ) => {
			if ( event.target === dialog ) {
				closeDetails( dialog );
			}
		} );
		dialog
			.querySelectorAll( '[data-details-close]' )
			.forEach( ( button ) => {
				button.addEventListener( 'click', () =>
					closeDetails( dialog )
				);
			} );
	} );

	root.querySelectorAll( '[data-details-open]' ).forEach( ( trigger ) => {
		trigger.addEventListener( 'click', () => {
			const dialog = document.getElementById(
				trigger.getAttribute( 'aria-controls' )
			);
			if ( ! dialog ) {
				return;
			}

			dialogOpener.set( dialog, trigger );
			document.body.classList.add( 'lmscfp-modal-open' );
			if ( typeof dialog.showModal === 'function' ) {
				dialog.showModal();
			} else {
				dialog.setAttribute( 'open', '' );
				dialog.classList.add( 'lmscfp-settings-dialog--fallback' );
			}

			window.setTimeout( () => {
				const closeButton = dialog.querySelector(
					'[data-details-close]'
				);
				if ( closeButton ) {
					closeButton.focus();
				}
			}, 0 );
		} );
	} );

	if (
		window.location.hash &&
		window.location.hash.startsWith( '#lmscfp-module-' )
	) {
		const target = document.querySelector( window.location.hash );
		if ( target ) {
			target.focus( { preventScroll: true } );
			target.scrollIntoView( { block: 'center' } );
		}
	}
} )();
