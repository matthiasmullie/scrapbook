/*
 * Loaded by the versions index of docs.scrapbook.cash. When that page is
 * shown in the iframe on www.scrapbook.cash/docs/, this script:
 * - adds the "is-embedded" class, which api-reference.css styles,
 * - opens version links in the full window instead of in the iframe,
 * - follows the light/dark theme of the embedding page,
 * - reports the height of the page, so the iframe can fit it.
 * When the page is opened directly, it does nothing.
 */
( function () {
	'use strict';

	if ( window.parent === window ) {
		return;
	}

	var allowedOrigins = [
			'https://www.scrapbook.cash',
			'https://scrapbook.cash',
			'http://localhost:4000',
			'http://127.0.0.1:4000'
		],
		root = document.documentElement;

	root.classList.add( 'is-embedded' );

	var base = document.createElement( 'base' );
	base.target = '_top';
	document.head.appendChild( base );

	window.addEventListener( 'message', function ( event ) {
		if ( allowedOrigins.indexOf( event.origin ) === -1 || !event.data || event.data.type !== 'scrapbook-theme' ) {
			return;
		}
		if ( event.data.theme === 'light' || event.data.theme === 'dark' ) {
			root.setAttribute( 'data-theme', event.data.theme );
		} else {
			root.removeAttribute( 'data-theme' );
		}
	} );

	function postHeight() {
		window.parent.postMessage( {
			type: 'scrapbook-api-height',
			height: Math.ceil( document.body.getBoundingClientRect().height )
		}, '*' );
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		postHeight();
		if ( window.ResizeObserver ) {
			new ResizeObserver( postHeight ).observe( document.body );
		} else {
			window.addEventListener( 'resize', postHeight );
		}
	} );
	// Web fonts can change the height after the DOM is ready.
	window.addEventListener( 'load', postHeight );
}() );
