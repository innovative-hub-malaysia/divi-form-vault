/**
 * Form Vault - a file in a Divi contact form, see includes/class-dfv-upload.php.
 *
 * The file goes to the website as soon as it is chosen. The form itself then carries its name and a secret. Everything
 * listens on the document, because Divi replaces the form after every try.
 *
 * @package FormVault
 */
( function () {
	'use strict';

	/** Seconds without any progress: then the upload counts as failed, and the form can go without the file. */
	var PATIENCE = 45;

	/** The parts of the field around an element. */
	function parts( el ) {
		var p = el.closest( '.fv-file' );
		return p && p.querySelector( '.fv-file-pick' ) ? {
			p: p,
			pick: p.querySelector( '.fv-file-pick' ),
			cfg: JSON.parse( p.querySelector( '.fv-file-pick' ).getAttribute( 'data-fv' ) ),
			text: p.querySelector( '.fv-file-text' ),
			token: p.querySelector( '.fv-file-token' ),
			say: p.querySelector( '.fv-file-say' ),
			x: p.querySelector( '.fv-file-x' )
		} : null;
	}

	/** Show and remember one state. */
	function set( f, say, name, token, wrong ) {
		f.say.textContent = say;
		f.text.value = name;
		f.token.value = token;
		f.text.classList.toggle( 'fv-wrong', !! wrong );
		f.text.classList.remove( 'et_contact_error' );
		f.x.hidden = ! name && ! f.p.fvSend;
	}

	function stop( f ) {
		var send = f.p.fvSend;
		f.p.fvSend = null;
		if ( send ) {
			send.abort();
		}
	}

	function choose( f ) {
		var file = f.pick.files && f.pick.files[ 0 ];
		if ( ! file ) {
			return;
		}
		stop( f );
		f.pick.value = ''; // So the same file can be chosen again.
		if ( file.type && f.cfg.kinds.indexOf( file.type ) < 0 ) {
			set( f, f.cfg.kind, '', '', true );
			return;
		}
		if ( file.size > f.cfg.max ) {
			set( f, f.cfg.size, '', '', true );
			return;
		}
		var send = new XMLHttpRequest();
		var data = new FormData();
		var clock;
		function alive() {
			clearTimeout( clock );
			clock = setTimeout( function () {
				send.abort(); // onloadend says that it failed.
			}, PATIENCE * 1000 );
		}
		data.append( 'file', file );
		f.p.fvSend = send;
		f.p.fvAsked = false;
		set( f, f.cfg.busy + ' ' + file.name, '', '' );
		send.upload.onprogress = function ( e ) {
			alive();
			if ( e.lengthComputable && f.p.fvSend === send ) {
				f.say.textContent = ( f.p.fvAsked ? f.cfg.wait : f.cfg.busy ) + ' ' + Math.round( 100 * e.loaded / e.total ) + '% ' + file.name;
			}
		};
		send.onloadend = function () {
			var answer = {};
			clearTimeout( clock );
			if ( f.p.fvSend !== send ) {
				return; // Removed, or another file was chosen.
			}
			f.p.fvSend = null;
			try {
				answer = JSON.parse( send.responseText ) || {};
			} catch ( e ) {} // eslint-disable-line no-empty
			var more = answer.data || {};
			if ( answer.success && more.token ) {
				set( f, file.name, file.name, more.token );
			} else if ( 'kind' === more.why || 'size' === more.why ) {
				set( f, more.text, '', '', true );
			} else {
				set( f, f.cfg.lost + ' (' + file.name + ')', file.name, f.cfg.failed, true ); // The form can go without it.
			}
		};
		send.open( 'POST', f.cfg.url );
		send.send( data );
		alive();
	}

	document.addEventListener( 'change', function ( e ) {
		var f = e.target.classList && e.target.classList.contains( 'fv-file-pick' ) && parts( e.target );
		if ( f ) {
			choose( f );
		}
	} );

	document.addEventListener( 'click', function ( e ) {
		var f = e.target.closest && e.target.closest( '.fv-file-x' ) && parts( e.target );
		if ( f ) {
			stop( f );
			set( f, f.say.getAttribute( 'data-hint' ), '', '' );
			f.pick.focus();
		}
	} );

	// Before Divi sees it: do not send the form while a file is on its way.
	document.addEventListener( 'submit', function ( e ) {
		Array.prototype.some.call( e.target.querySelectorAll( '.fv-file' ), function ( p ) {
			if ( ! p.fvSend ) {
				return false;
			}
			e.preventDefault();
			e.stopImmediatePropagation();
			p.fvAsked = true;
			p.querySelector( '.fv-file-say' ).textContent = parts( p.querySelector( '.fv-file-pick' ) ).cfg.wait;
			return true;
		} );
	}, true );

	// A cache plugin can start this script late, after a file was chosen.
	Array.prototype.forEach.call( document.querySelectorAll( '.fv-file-pick' ), function ( pick ) {
		choose( parts( pick ) );
	} );
}() );
