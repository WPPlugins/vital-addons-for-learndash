/* eslint-disable no-alert -- Native confirmation deliberately protects irreversible journal deletion. */
( () => {
	'use strict';
	const { __ } = wp.i18n;
	document.querySelectorAll( '[data-bulk-access]' ).forEach( ( root ) => {
		const status = root.querySelector( '[data-bulk-status]' );
		const results = root.querySelector( '[data-bulk-results]' );
		const confirmation = root.querySelector( '[data-bulk-confirm]' );
		const buttons = Array.from(
			root.querySelectorAll( '[data-bulk-operation]' )
		);
		let job = { token: '', items: [] };
		let busy = false;
		const labels = {
			pending: __( 'Ready', 'vital-addons-for-learndash' ),
			applied: __( 'Changed to Closed', 'vital-addons-for-learndash' ),
			skipped: __(
				'Skipped: settings changed or access lost',
				'vital-addons-for-learndash'
			),
			'rolled-back': __(
				'Restored to Open',
				'vital-addons-for-learndash'
			),
			'rollback-conflict': __(
				'Not restored: settings changed or access lost',
				'vital-addons-for-learndash'
			),
		};
		const refreshButtons = () => {
			buttons.forEach( ( button ) => {
				const operation = button.dataset.bulkOperation;
				let allowed = ! busy;
				if ( [ 'apply', 'rollback', 'clear' ].includes( operation ) ) {
					allowed =
						allowed && Boolean( job.token ) && confirmation.checked;
				}
				if ( operation === 'apply' ) {
					allowed =
						allowed &&
						job.items.some( ( row ) => row.state === 'pending' );
				}
				if ( operation === 'rollback' ) {
					allowed =
						allowed &&
						job.items.some( ( row ) =>
							[ 'applied', 'rollback-conflict' ].includes(
								row.state
							)
						);
				}
				button.disabled = ! allowed;
			} );
			root.setAttribute( 'aria-busy', String( busy ) );
		};
		confirmation.addEventListener( 'change', refreshButtons );
		const render = () => {
			results.replaceChildren();
			if ( ! job.items.length ) {
				return;
			}
			const table = document.createElement( 'table' );
			table.className = 'widefat striped';
			const caption = table.createCaption();
			caption.textContent = __(
				'Selected courses: Open → Closed',
				'vital-addons-for-learndash'
			);
			const head = table.createTHead().insertRow();
			[
				__( 'Course', 'vital-addons-for-learndash' ),
				__( 'Result', 'vital-addons-for-learndash' ),
			].forEach( ( label ) => {
				const th = document.createElement( 'th' );
				th.scope = 'col';
				th.textContent = label;
				head.appendChild( th );
			} );
			const body = table.createTBody();
			job.items.forEach( ( item ) => {
				const row = body.insertRow();
				row.insertCell().textContent = `${ item.title } (#${ item.id })`;
				row.insertCell().textContent =
					labels[ item.state ] || item.state;
			} );
			results.appendChild( table );
		};
		buttons.forEach( ( button ) =>
			button.addEventListener( 'click', async () => {
				if ( busy ) {
					return;
				}
				const operation = button.dataset.bulkOperation;
				if (
					operation === 'clear' &&
					! window.confirm(
						__(
							'Delete this operation’s history? Course changes will remain and this tool will no longer be able to roll them back.',
							'vital-addons-for-learndash'
						)
					)
				) {
					return;
				}
				busy = true;
				refreshButtons();
				status.textContent = __(
					'Processing… Keep this window open.',
					'vital-addons-for-learndash'
				);
				const body = new URLSearchParams( {
					action: 'lmscfp_bulk_access',
					nonce: root.dataset.nonce,
					operation,
					token: job.token,
					course_ids: root.querySelector( '[data-bulk-ids]' ).value,
					confirm: confirmation.checked ? 'yes' : 'no',
				} );
				try {
					const response = await fetch( root.dataset.endpoint, {
						method: 'POST',
						credentials: 'same-origin',
						body,
					} );
					const payload = await response.json();
					if ( ! response.ok || ! payload.success ) {
						throw new Error(
							payload.data?.message ||
								__(
									'Request failed. Load the saved operation before retrying.',
									'vital-addons-for-learndash'
								)
						);
					}
					job = payload.data;
					render();
					status.textContent = job.items.length
						? __(
								'Operation loaded. Review the results below. Confirm again to process another batch or roll back.',
								'vital-addons-for-learndash'
						  )
						: __(
								'No saved operation. Enter course IDs to create a preview.',
								'vital-addons-for-learndash'
						  );
				} catch ( error ) {
					status.textContent =
						error.message ||
						__(
							'Network error. Load the saved operation before retrying.',
							'vital-addons-for-learndash'
						);
				} finally {
					confirmation.checked = false;
					busy = false;
					refreshButtons();
				}
			} )
		);
	} );
} )();
