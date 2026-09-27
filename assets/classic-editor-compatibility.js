( () => {
	'use strict';

	const originalData = window.wp && window.wp.data;
	if ( ! originalData || 'function' !== typeof originalData.subscribe ) {
		return;
	}

	const originalSubscribe = originalData.subscribe;
	const guardedSubscribe = function ( callback ) {
		const currentScript = document.currentScript;
		const callbackSource =
			'function' === typeof callback
				? Function.prototype.toString.call( callback )
				: '';
		const isLearnDashQuizSubscription =
			( currentScript &&
				'string' === typeof currentScript.src &&
				currentScript.src.includes( '/wpProQuiz_admin' ) ) ||
			( callbackSource.includes( 'core/editor' ) &&
				callbackSource.includes( 'isSavingPost' ) &&
				callbackSource.includes( 'didPostSaveRequestSucceed' ) &&
				callbackSource.includes( '/ldlms/v2/sfwd-quiz/' ) );

		if ( ! isLearnDashQuizSubscription || 'function' !== typeof callback ) {
			return originalSubscribe.apply( originalData, arguments );
		}

		return originalSubscribe.call( originalData, () => {
			const editor = originalData.select( 'core/editor' );
			if ( ! editor ) {
				return;
			}

			callback();
		} );
	};

	const guardedData = new Proxy( originalData, {
		get: ( target, property, receiver ) =>
			'subscribe' === property
				? guardedSubscribe
				: Reflect.get( target, property, receiver ),
	} );

	window.wp.data = guardedData;
	const restoreDataNamespace = () => {
		if ( guardedData === window.wp.data ) {
			window.wp.data = originalData;
		}
	};
	window.addEventListener(
		'load',
		() => window.setTimeout( restoreDataNamespace, 0 ),
		{ once: true }
	);
} )();
