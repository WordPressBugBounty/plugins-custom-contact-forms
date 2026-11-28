/**
 * Anonymous form stats: views, starts, and the field people stop on.
 *
 * Sends counts only. No cookies, no IDs, nothing the visitor typed. The
 * traffic source is remembered for this browser tab only (sessionStorage), so
 * a visitor who lands from Google and opens the contact page two clicks later
 * still counts as coming from Google.
 *
 * @package Custom_Contact_Forms
 * @since   7.22.0
 */
( function() {
	'use strict';

	var settings = window.ccfSettings || {};
	var url = settings.ajaxurl;

	if ( ! url || ! document.querySelectorAll ) {
		return;
	}

	function send( data ) {
		var body = new FormData();
		var key;

		for ( key in data ) {
			if ( Object.prototype.hasOwnProperty.call( data, key ) ) {
				body.append( key, data[ key ] );
			}
		}

		try {
			if ( navigator.sendBeacon && navigator.sendBeacon( url, body ) ) {
				return;
			}
		} catch ( e ) {}

		if ( window.fetch ) {
			fetch( url, { method: 'POST', body: body, credentials: 'same-origin', keepalive: true } ).catch( function() {} );
		}
	}

	// Where this visit came from: a utm_source, the referring site, or direct.
	function source() {
		var stored = '';
		var found = 'direct';

		try {
			stored = window.sessionStorage.getItem( 'ccf_src' ) || '';
		} catch ( e ) {}

		if ( stored ) {
			return stored;
		}

		try {
			var params = new URLSearchParams( window.location.search );
			var utm = params.get( 'utm_source' );

			if ( utm ) {
				found = 'utm:' + utm.toLowerCase().slice( 0, 40 );
			} else if ( document.referrer ) {
				var host = new URL( document.referrer ).hostname.toLowerCase();

				if ( host && host !== window.location.hostname.toLowerCase() ) {
					found = host;
				}
			}
		} catch ( e ) {}

		try {
			window.sessionStorage.setItem( 'ccf_src', found );
		} catch ( e ) {}

		return found;
	}

	function device() {
		var width = window.innerWidth || document.documentElement.clientWidth || 1200;

		if ( width < 768 ) {
			return 'mobile';
		}

		return width <= 1024 ? 'tablet' : 'desktop';
	}

	function slugOf( el ) {
		var name = el && el.getAttribute ? ( el.getAttribute( 'name' ) || '' ) : '';
		var match = name.match( /^ccf_field_([^\[]+)/ );

		return match ? match[1] : '';
	}

	var src = source();
	var dev = device();

	// Shared with add-ons (Custom Contact Forms Pro reads these).
	window.ccfFormStats = { source: src, device: dev };

	function watch( wrapper ) {
		var id = wrapper.getAttribute( 'data-form-id' );
		var form = wrapper.querySelector( 'form' );
		var started = false;
		var sent = false;
		var lastField = '';

		if ( ! id || ! form ) {
			return;
		}

		function onActivity( event ) {
			var slug = slugOf( event.target );

			if ( ! slug ) {
				return;
			}

			lastField = slug;

			if ( ! started ) {
				started = true;
				send( { action: 'ccf_form_start', form_id: id, source: src, device: dev } );
			}
		}

		form.addEventListener( 'input', onActivity, true );
		form.addEventListener( 'change', onActivity, true );
		form.addEventListener( 'focusin', function( event ) {
			var slug = slugOf( event.target );

			if ( slug && started ) {
				lastField = slug;
			}
		}, true );

		var quitField = null;

		function done() {
			return sent || !! wrapper.querySelector( '.ccf-form-complete' );
		}

		// Counted when the visitor switches away (reliable on phones, where
		// closing a page often sends nothing) and taken back if they return.
		function leave() {
			if ( started && ! done() && null === quitField ) {
				quitField = lastField;
				send( { action: 'ccf_form_quit', form_id: id, field: quitField } );
			}
		}

		function back() {
			if ( null !== quitField && ! done() ) {
				send( { action: 'ccf_form_resume', form_id: id, field: quitField } );
				quitField = null;
			}
		}

		form.addEventListener( 'submit', function() {
			if ( null !== quitField ) {
				back();
			}
			sent = true;
		}, true );

		if ( window.jQuery ) {
			window.jQuery( form ).on( 'ccfFormSuccess', function() {
				if ( null !== quitField ) {
					back();
				}
				sent = true;
			} );
		}

		document.addEventListener( 'visibilitychange', function() {
			if ( 'hidden' === document.visibilityState ) {
				leave();
			} else {
				back();
			}
		} );

		window.addEventListener( 'pagehide', leave );
		window.addEventListener( 'pageshow', function( event ) {
			if ( event.persisted ) {
				back();
			}
		} );
	}

	function init() {
		var wrappers = document.querySelectorAll( '.ccf-form-wrapper[data-form-id]' );
		var seen = {};
		var i;

		for ( i = 0; i < wrappers.length; i++ ) {
			var id = wrappers[ i ].getAttribute( 'data-form-id' );

			if ( ! id ) {
				continue;
			}

			if ( ! seen[ id ] ) {
				seen[ id ] = true;
				send( { action: 'ccf_form_view', form_id: id, source: src, device: dev } );
			}

			watch( wrappers[ i ] );
		}
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
