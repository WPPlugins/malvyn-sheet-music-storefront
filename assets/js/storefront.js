/**
 * Malvyn Sheet Music Storefront — storefront behaviour.
 *
 * Vanilla JS (no dependencies). Handles: checkout creation with
 * the visitor's recording upload (the browser is then sent to
 * Stripe's hosted checkout), and the tracking panel: confirming
 * the payment server-side on return and polling the purchase
 * status until the three files are ready, then rendering their
 * download links in order (lead sheet PDF, MusicXML, MIDI).
 */
( function () {
	'use strict';

	var TERMINAL = { imported: true, failed: true, import_failed: true, expired: true };

	function onReady( fn ) {
		if ( document.readyState === 'loading' ) {
			document.addEventListener( 'DOMContentLoaded', fn );
		} else {
			fn();
		}
	}

	function post( data ) {
		var body;
		if ( data instanceof FormData ) {
			body = data;
		} else {
			body = new URLSearchParams();
			Object.keys( data ).forEach( function ( key ) {
				body.append( key, data[ key ] );
			} );
			body = body.toString();
		}
		return fetch( window.mssmStorefront.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: data instanceof FormData ? {} : { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body
		} ).then( function ( response ) {
			return response.json();
		} );
	}

	function initStorefront( root ) {
		var form = root.querySelector( '.mssm-form-sheetmusic' );
		var message = root.querySelector( '.mssm-message' );
		if ( ! form ) {
			return;
		}

		function setMessage( text, kind ) {
			if ( ! message ) {
				return;
			}
			message.textContent = text || '';
			message.className = 'mssm-message' + ( kind ? ' mssm-message-' + kind : '' );
		}

		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			var fileInput = form.querySelector( '.mssm-audio-file' );
			if ( ! fileInput.files || ! fileInput.files.length ) {
				setMessage( window.mssmStorefront.strings.needAudio, 'error' );
				return;
			}
			// The uploaded recording is sent to the processing
			// service before payment — that needs the visitor's
			// explicit consent (the server enforces the same gate;
			// this is the friendly stop).
			var consent = form.querySelector( '.mssm-media-consent' );
			if ( consent && ! consent.checked ) {
				setMessage( window.mssmStorefront.strings.needConsent, 'error' );
				return;
			}
			var button = form.querySelector( '.mssm-submit' );
			var originalLabel = button ? button.textContent : '';
			if ( button ) {
				button.disabled = true;
				button.textContent = window.mssmStorefront.strings.working;
			}
			setMessage( '', '' );

			var body = new FormData();
			body.append( 'action', 'mssm_create_checkout' );
			body.append( 'nonce', window.mssmStorefront.nonce );
			body.append( 'return_url', window.location.href.split( '?' )[ 0 ].split( '#' )[ 0 ] );
			body.append( 'audio_file', fileInput.files[ 0 ] );
			if ( consent && consent.checked ) {
				body.append( 'media_consent', '1' );
			}
			body.append( 'song_title', form.querySelector( '.mssm-song-title' ).value );
			body.append( 'words_by', form.querySelector( '.mssm-words-by' ).value );
			body.append( 'lyrics', form.querySelector( '.mssm-lyrics' ).value );

			post( body )
				.then( function ( payload ) {
					if ( ! payload || ! payload.success ) {
						if ( button ) {
							button.disabled = false;
							button.textContent = originalLabel;
						}
						setMessage(
							( payload && payload.data && payload.data.message ) ||
								window.mssmStorefront.strings.networkError,
							'error'
						);
						return;
					}
					setMessage( window.mssmStorefront.strings.redirecting, 'success' );
					window.location.href = payload.data.checkout_url;
				} )
				.catch( function () {
					if ( button ) {
						button.disabled = false;
						button.textContent = originalLabel;
					}
					setMessage( window.mssmStorefront.strings.networkError, 'error' );
				} );
		} );
	}

	function initTracking( panel ) {
		var token = panel.getAttribute( 'data-mssm-token' );
		if ( ! token ) {
			return;
		}
		var statusEl = panel.querySelector( '.mssm-tracking-status' );
		var labelEl = panel.querySelector( '.mssm-tracking-label' );
		var timer = null;

		function currentStatus() {
			return statusEl ? statusEl.getAttribute( 'data-mssm-status' ) : '';
		}

		function applyUpdate( job ) {
			if ( ! statusEl || ! job ) {
				return;
			}
			statusEl.setAttribute( 'data-mssm-status', job.status );
			if ( labelEl && job.label ) {
				labelEl.textContent = job.label;
			}
			if ( job.status === 'imported' && job.files && ! panel.querySelector( '.mssm-tracking-files' ) ) {
				var list = document.createElement( 'ul' );
				list.className = 'mssm-tracking-files';
				job.files.forEach( function ( file ) {
					if ( ! file.url ) {
						return;
					}
					var li = document.createElement( 'li' );
					var a = document.createElement( 'a' );
					a.className = 'mssm-download';
					a.href = file.url;
					a.setAttribute( 'download', '' );
					a.textContent = file.label;
					li.appendChild( a );
					list.appendChild( li );
				} );
				panel.appendChild( list );
			}
			schedule();
		}

		function schedule() {
			if ( timer ) {
				window.clearTimeout( timer );
				timer = null;
			}
			if ( ! TERMINAL[ currentStatus() ] ) {
				timer = window.setTimeout( poll, window.mssmStorefront.pollInterval );
			}
		}

		function poll() {
			post( {
				action: 'mssm_job_status',
				nonce: window.mssmStorefront.nonce,
				token: token
			} )
				.then( function ( payload ) {
					if ( payload && payload.success ) {
						applyUpdate( payload.data );
					} else {
						schedule();
					}
				} )
				.catch( schedule );
		}

		if ( panel.hasAttribute( 'data-mssm-confirm' ) ) {
			// Just back from Stripe: ask the server to verify the
			// payment (it reads the session back from Stripe itself)
			// and start the transcription.
			post( {
				action: 'mssm_confirm_payment',
				nonce: window.mssmStorefront.nonce,
				token: token
			} )
				.then( function ( payload ) {
					if ( payload && payload.success ) {
						applyUpdate( payload.data );
					}
					schedule();
				} )
				.catch( schedule );
		} else {
			schedule();
		}
	}

	onReady( function () {
		if ( ! window.mssmStorefront ) {
			return;
		}
		document.querySelectorAll( '.mssm-storefront' ).forEach( initStorefront );
		document.querySelectorAll( '.mssm-tracking' ).forEach( initTracking );
	} );
} )();
