( function () {
	'use strict';

	const hasMatchMedia = typeof window.matchMedia === 'function';
	const narrowQuery = hasMatchMedia
		? window.matchMedia( '(max-width: 782px)' )
		: null;
	const touchQuery = hasMatchMedia
		? window.matchMedia( '(hover: none) and (pointer: coarse)' )
		: null;
	const iframeSelector = '.ld-video[data-video-progression="true"] iframe';
	const mediaSelector =
		'.ld-video[data-video-progression="true"] video, .ld-video[data-video-progression="true"] audio';
	let active = false;
	let observer = null;

	function isMobileContext() {
		const isNarrow = narrowQuery
			? narrowQuery.matches
			: typeof window.innerWidth === 'number' && window.innerWidth <= 782;
		const isTouchFirst = touchQuery ? touchQuery.matches : false;

		return isNarrow || isTouchFirst;
	}

	function disableIframeAutoplay( iframe ) {
		const source = iframe.getAttribute( 'src' );
		if ( ! source ) {
			return;
		}

		try {
			const url = new URL( source, window.location.href );
			if ( url.searchParams.get( 'autoplay' ) === '1' ) {
				// LearnDash permits hidden Vimeo controls only with autoplay.
				// Request manual play in the same reload that stops autoplay.
				if (
					url.hostname === 'player.vimeo.com' &&
					url.searchParams.get( 'controls' ) === '0'
				) {
					url.searchParams.set( 'controls', '1' );
				}
				url.searchParams.set( 'autoplay', '0' );
				iframe.setAttribute( 'src', url.toString() );
			}
		} catch {
			// Preserve an unparseable third-party URL rather than replacing the embed.
		}
	}

	function disableNativeAutoplay( media, stopControllerAutoplay ) {
		const requestedAutoplay =
			stopControllerAutoplay === true ||
			media.autoplay === true ||
			( typeof media.hasAttribute === 'function' &&
				media.hasAttribute( 'autoplay' ) );

		media.autoplay = false;
		media.removeAttribute( 'autoplay' );

		if (
			requestedAutoplay &&
			media.paused !== true &&
			typeof media.pause === 'function'
		) {
			media.pause();
		}
	}

	function eachMatch( root, selector, callback ) {
		if ( typeof root.querySelectorAll !== 'function' ) {
			return;
		}

		Array.prototype.forEach.call(
			root.querySelectorAll( selector ),
			callback
		);
	}

	function guard( root, stopControllerAutoplay ) {
		if ( ! root ) {
			return;
		}

		if (
			typeof root.matches === 'function' &&
			root.matches( iframeSelector )
		) {
			disableIframeAutoplay( root );
		}

		if (
			typeof root.matches === 'function' &&
			root.matches( mediaSelector )
		) {
			disableNativeAutoplay( root, stopControllerAutoplay );
		}

		eachMatch( root, iframeSelector, disableIframeAutoplay );
		eachMatch( root, mediaSelector, function ( media ) {
			disableNativeAutoplay( media, stopControllerAutoplay );
		} );
	}

	function observeProgressionMedia() {
		if (
			observer ||
			typeof window.MutationObserver !== 'function' ||
			! document.documentElement
		) {
			return;
		}

		observer = new window.MutationObserver( function ( records ) {
			Array.prototype.forEach.call( records, function ( record ) {
				if ( record.type === 'attributes' ) {
					guard( record.target );
					return;
				}

				Array.prototype.forEach.call( record.addedNodes, guard );
			} );
		} );

		observer.observe( document.documentElement, {
			childList: true,
			subtree: true,
			attributes: true,
			attributeFilter: [ 'src', 'autoplay' ],
		} );
	}

	function activateIfNeeded() {
		if ( active || ! isMobileContext() ) {
			return;
		}

		active = true;
		window.lmscfpMobileAutoplayGuard = true;
		if ( document.documentElement ) {
			document.documentElement.setAttribute(
				'data-lmscfp-mobile-video-guard',
				'active'
			);
		}

		let stopControllerAutoplay = false;
		if (
			typeof window.learndash_video_data === 'object' &&
			window.learndash_video_data !== null &&
			window.learndash_video_data.lmscfp_disable_mobile_autoplay
		) {
			stopControllerAutoplay =
				window.learndash_video_data.videos_auto_start === true ||
				window.learndash_video_data.videos_auto_start === 1 ||
				window.learndash_video_data.videos_auto_start === '1';
			if (
				stopControllerAutoplay &&
				window.learndash_video_data.videos_found_provider === 'vimeo'
			) {
				window.learndash_video_data.videos_show_controls = '1';
			}
			window.learndash_video_data.videos_auto_start = false;
		}

		observeProgressionMedia();

		if ( document.readyState === 'loading' ) {
			document.addEventListener( 'DOMContentLoaded', function () {
				guard( document, stopControllerAutoplay );
			} );
		} else {
			guard( document, stopControllerAutoplay );
		}
	}

	function listenForActivation( query ) {
		if ( ! query ) {
			return;
		}

		if ( typeof query.addEventListener === 'function' ) {
			query.addEventListener( 'change', activateIfNeeded );
		} else if ( typeof query.addListener === 'function' ) {
			query.addListener( activateIfNeeded );
		}
	}

	listenForActivation( narrowQuery );
	listenForActivation( touchQuery );

	if ( typeof window.addEventListener === 'function' ) {
		window.addEventListener( 'resize', activateIfNeeded );
	}

	activateIfNeeded();
} )();
