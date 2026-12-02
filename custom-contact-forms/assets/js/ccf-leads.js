/**
 * Missed leads: once a visitor has typed a valid email or phone number into a form, save
 * what they have typed so far, so the site owner can follow up if they leave
 * without sending. Sending the form removes the saved copy.
 *
 * Passwords, files, signatures and payment fields are never read. The server
 * keeps only contact-style fields as an extra safeguard. Saved leads stay on
 * this site and are deleted automatically after a set number of days.
 *
 * @package Custom_Contact_Forms
 * @since   7.22.0
 */
( function() {
	'use strict';

	var cfg = window.ccfLeads;

	if ( ! cfg || ! cfg.ajaxUrl || ! document.querySelectorAll || ! window.FormData ) {
		return;
	}

	var SKIP_TYPES = [ 'password', 'file', 'hidden', 'submit', 'button', 'image', 'reset' ];
	var SKIP_FIELDS = [ 'signature', 'file', 'upload', 'stripe-card', 'paypal', 'password', 'recaptcha', 'simple-captcha', 'html', 'section-header', 'hidden' ];
	var EMAIL = /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/;
	var EMAIL_INPUTS = '[data-field-type="email"] input[name^="ccf_field_"], input[type="email"][name^="ccf_field_"]';
	var PHONE_LABEL = new RegExp( '\\b(' + ( cfg.phoneLabel || 'phone|tel|mobile|cell' ) + ')\\b', 'i' );

	function token() {
		var bytes = new Uint8Array( 16 );
		var out = '';
		var i;

		if ( window.crypto && window.crypto.getRandomValues ) {
			window.crypto.getRandomValues( bytes );
		} else {
			for ( i = 0; i < 16; i++ ) {
				bytes[ i ] = Math.floor( Math.random() * 256 );
			}
		}

		for ( i = 0; i < 16; i++ ) {
			out += ( '0' + bytes[ i ].toString( 16 ) ).slice( -2 );
		}

		return out;
	}

	function send( data, unloading ) {
		var body = new FormData();
		var key;

		for ( key in data ) {
			if ( Object.prototype.hasOwnProperty.call( data, key ) ) {
				body.append( key, data[ key ] );
			}
		}

		if ( unloading && navigator.sendBeacon ) {
			try {
				if ( navigator.sendBeacon( cfg.ajaxUrl, body ) ) {
					return;
				}
			} catch ( e ) {}
		}

		if ( window.fetch ) {
			fetch( cfg.ajaxUrl, { method: 'POST', body: body, credentials: 'same-origin', keepalive: true } ).catch( function() {} );
		}
	}

	function fieldName( el ) {
		var name = el.getAttribute( 'name' ) || '';
		var match = name.match( /^ccf_field_(.+)$/ );

		return match ? match[1] : '';
	}

	function skipped( el ) {
		if ( SKIP_TYPES.indexOf( ( el.type || '' ).toLowerCase() ) !== -1 ) {
			return true;
		}

		var wrap = el.closest ? el.closest( '[data-field-type]' ) : null;

		return !! ( wrap && SKIP_FIELDS.indexOf( wrap.getAttribute( 'data-field-type' ) ) !== -1 );
	}

	function collect( form ) {
		var values = {};
		var i;

		for ( i = 0; i < form.elements.length; i++ ) {
			var el = form.elements[ i ];
			var name = fieldName( el );

			if ( ! name || skipped( el ) ) {
				continue;
			}

			if ( ( 'checkbox' === el.type || 'radio' === el.type ) && ! el.checked ) {
				continue;
			}

			// Dropdowns and sliders always have a value; only count them once
			// the visitor changed them.
			if ( ( 'range' === el.type || 0 === ( el.type || '' ).indexOf( 'select' ) ) && ! el.hasAttribute( 'data-ccf-moved' ) ) {
				continue;
			}

			var value = el.value;

			if ( 'select-multiple' === el.type ) {
				value = Array.prototype.filter.call( el.options, function( o ) {
					return o.selected;
				} ).map( function( o ) {
					return o.value;
				} );
			}

			if ( '' === value || ( value && value.length === 0 ) ) {
				continue;
			}

			name = name.replace( /\[\]$/, '' );

			if ( Object.prototype.hasOwnProperty.call( values, name ) ) {
				values[ name ] = [].concat( values[ name ], value );
			} else {
				values[ name ] = value;
			}
		}

		return values;
	}

	// Phone fields, and plain text fields labelled like one ("Phone", "Mobile").
	function phoneInputs( form ) {
		var out = Array.prototype.slice.call( form.querySelectorAll( '[data-field-type="phone"] input[name^="ccf_field_"], input[type="tel"][name^="ccf_field_"]' ) );
		var texts = form.querySelectorAll( '[data-field-type="single-line-text"]' );
		var i;

		for ( i = 0; i < texts.length; i++ ) {
			var label = texts[ i ].querySelector( 'label' );
			var input = texts[ i ].querySelector( 'input[name^="ccf_field_"]' );

			if ( label && input && PHONE_LABEL.test( label.textContent || '' ) ) {
				out.push( input );
			}
		}

		return out;
	}

	function validPhone( value ) {
		var digits = ( value || '' ).replace( /\D+/g, '' ).length;
		return digits >= 7 && digits <= 15 && ! /[a-z]{3,}/i.test( value || '' );
	}

	// A valid email address or phone number has been typed.
	function hasContact( form ) {
		var inputs = form.querySelectorAll( EMAIL_INPUTS );
		var phones = phoneInputs( form );
		var i;

		for ( i = 0; i < inputs.length; i++ ) {
			if ( EMAIL.test( ( inputs[ i ].value || '' ).trim() ) ) {
				return true;
			}
		}

		for ( i = 0; i < phones.length; i++ ) {
			if ( validPhone( ( phones[ i ].value || '' ).trim() ) ) {
				return true;
			}
		}

		return false;
	}

	// Put saved answers back into the form, by input name.
	function fill( form, values ) {
		Object.keys( values ).forEach( function( key ) {
			var wanted = [].concat( values[ key ] ).map( String );
			var inputs = form.querySelectorAll( '[name="ccf_field_' + key + '"], [name="ccf_field_' + key + '[]"]' );

			Array.prototype.forEach.call( inputs, function( el ) {
				var type = ( el.type || '' ).toLowerCase();

				if ( skipped( el ) ) {
					return;
				}

				if ( 'checkbox' === type || 'radio' === type ) {
					el.checked = wanted.indexOf( el.value ) !== -1;
				} else if ( 0 === type.indexOf( 'select' ) ) {
					Array.prototype.forEach.call( el.options, function( o ) {
						o.selected = wanted.indexOf( o.value ) !== -1;
					} );
					el.setAttribute( 'data-ccf-moved', '1' );
				} else {
					el.value = wanted.join( ', ' );

					if ( 'range' === type ) {
						el.setAttribute( 'data-ccf-moved', '1' );
					}
				}

				el.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			} );
		} );
	}

	function watch( wrapper ) {
		var formId = parseInt( wrapper.getAttribute( 'data-form-id' ), 10 );
		var form = wrapper.querySelector( 'form' );

		if ( ! formId || ! form || cfg.excluded.indexOf( formId ) !== -1 ) {
			return;
		}

		// Only forms with an Email or Phone field can produce a lead.
		if ( ! form.querySelector( EMAIL_INPUTS ) && ! phoneInputs( form ).length ) {
			return;
		}

		var resume = cfg.resume && parseInt( cfg.resume.formId, 10 ) === formId ? cfg.resume : null;
		var id = resume && /^[a-f0-9]{32}$/.test( resume.token || '' ) ? resume.token : token();
		var dirty = false;
		var done = false;
		var timer = null;
		var last = '';

		var hidden = document.createElement( 'input' );
		hidden.type = 'hidden';
		hidden.name = 'ccf_lead_token';
		hidden.value = id;
		form.appendChild( hidden );

		// A "finish your form" link: fill in what they typed last time.
		if ( resume && resume.values ) {
			fill( form, resume.values );
		}

		var extra = cfg.noticeExtra && cfg.noticeExtra[ formId ] ? cfg.noticeExtra[ formId ] : '';

		if ( cfg.notice || extra ) {
			var notice = document.createElement( 'p' );
			var submit = form.querySelector( '[type="submit"]' );
			notice.className = 'ccf-lead-notice';
			notice.textContent = ( cfg.notice + ' ' + extra ).trim();

			if ( submit && submit.parentNode ) {
				submit.parentNode.parentNode.insertBefore( notice, submit.parentNode );
			} else {
				form.appendChild( notice );
			}
		}

		function save( unloading ) {
			clearTimeout( timer );

			if ( done || ! dirty || wrapper.querySelector( '.ccf-form-complete' ) || ! hasContact( form ) ) {
				return;
			}

			dirty = false;

			var stats = window.ccfFormStats || {};

			send( {
				action: 'ccf_save_lead',
				form_id: formId,
				token: id,
				fields: JSON.stringify( collect( form ) ),
				last: last,
				source: stats.source || '',
				device: stats.device || '',
				page: window.location.href
			}, unloading );
		}

		function onChange( event ) {
			var name = fieldName( event.target );

			if ( ! name || skipped( event.target ) ) {
				return;
			}

			if ( 'range' === event.target.type || 0 === ( event.target.type || '' ).indexOf( 'select' ) ) {
				event.target.setAttribute( 'data-ccf-moved', '1' );
			}

			last = name;
			dirty = true;
			clearTimeout( timer );
			timer = setTimeout( function() {
				save( false );
			}, 2500 );
		}

		form.addEventListener( 'input', onChange, true );
		form.addEventListener( 'change', onChange, true );

		form.addEventListener( 'submit', function() {
			done = true;
			clearTimeout( timer );

			// If the form was not accepted (an error shown, no thank-you
			// message), keep saving so the visitor is not lost.
			setTimeout( function() {
				if ( ! wrapper.querySelector( '.ccf-form-complete' ) && document.body.contains( form ) ) {
					done = false;
					dirty = true;
				}
			}, 8000 );
		}, true );

		if ( window.jQuery ) {
			window.jQuery( form ).on( 'ccfFormError', function() {
				done = false;
				dirty = true;
			} );
		}

		document.addEventListener( 'visibilitychange', function() {
			if ( 'hidden' === document.visibilityState ) {
				save( true );
			}
		} );

		window.addEventListener( 'pagehide', function() {
			save( true );
		} );
	}

	function init() {
		var wrappers = document.querySelectorAll( '.ccf-form-wrapper[data-form-id]' );
		var i;

		for ( i = 0; i < wrappers.length; i++ ) {
			watch( wrappers[ i ] );
		}
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
