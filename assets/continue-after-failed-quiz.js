( function ( window, document ) {
	'use strict';

	if ( ! window.jQuery ) {
		return;
	}

	const quizSelector = '.wpProQuiz_content';

	function getQuizId( quiz ) {
		let meta;

		try {
			meta = JSON.parse( quiz.getAttribute( 'data-quiz-meta' ) || '' );
		} catch {
			return '';
		}

		if (
			! meta ||
			! /^[1-9][0-9]*$/.test( String( meta.quiz_post_id || '' ) )
		) {
			return '';
		}

		return String( meta.quiz_post_id );
	}

	function getOccurrenceIndex( quiz, quizId ) {
		const quizzes = document.querySelectorAll( quizSelector );
		let occurrence = 0;
		let index;

		for ( index = 0; index < quizzes.length; index += 1 ) {
			if ( quizzes[ index ] === quiz ) {
				return occurrence;
			}

			if ( getQuizId( quizzes[ index ] ) === quizId ) {
				occurrence += 1;
			}
		}

		return -1;
	}

	function revealContinueLink( quiz ) {
		const quizId = getQuizId( quiz );
		const links = window.lmscfpFailedQuizContinueLinks || {};
		if ( ! quizId || ! Array.isArray( links[ quizId ] ) ) {
			return;
		}

		const index = getOccurrenceIndex( quiz, quizId );
		const link = index >= 0 ? links[ quizId ][ index ] : '';
		const slot = quiz.querySelector( '.quiz_continue_link' );

		if ( ! slot || typeof link !== 'string' || '' === link ) {
			return;
		}

		slot.innerHTML = link;
		slot.style.display = '';
	}

	function revealAfterLearnDash( event ) {
		const quiz = event.currentTarget;
		if ( ! quiz ) {
			return;
		}

		const reveal = function () {
			revealContinueLink( quiz );
		};

		if ( typeof window.requestAnimationFrame === 'function' ) {
			window.requestAnimationFrame( reveal );
			return;
		}

		window.setTimeout( reveal, 0 );
	}

	window
		.jQuery( document )
		.on(
			'learndash-quiz-finished-failed.lmscfp',
			quizSelector,
			revealAfterLearnDash
		);
} )( window, document );
