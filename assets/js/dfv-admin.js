/* Form Vault in wp-admin: questions before a big step, copy an enquiry, the filter, the short message. */
( function () {
	'use strict';
	var box = document.querySelector( '.fv' );
	if ( ! box ) {
		return;
	}
	var asked = null;

	function toast( text ) {
		var old = box.querySelector( '.fv-toast' );
		if ( old ) {
			old.remove();
		}
		var el = document.createElement( 'div' );
		el.className = 'fv-toast';
		el.setAttribute( 'role', 'status' );
		box.appendChild( el );
		el.textContent = text;
		leave( el, 3000 );
	}

	// Not while the mouse or the keyboard is in it: somebody wants to press "Undo".
	function leave( el, ms ) {
		setTimeout( function () {
			if ( el.matches( ':hover' ) || el.contains( document.activeElement ) ) {
				leave( el, 2000 );
			} else {
				el.remove();
			}
		}, ms );
	}

	function copy( button ) {
		var text = document.getElementById( 'fv-copy' );
		function byHand() {
			text.hidden = false;
			text.scrollIntoView( { block: 'center' } );
			text.focus();
			text.select();
			toast( button.dataset.hand );
		}
		if ( ! navigator.clipboard ) { // Only on a page with https.
			byHand();
			return;
		}
		navigator.clipboard.writeText( text.value ).then( function () {
			toast( button.dataset.copy );
		}, byHand );
	}

	box.addEventListener( 'click', function ( e ) {
		var button = e.target.closest( 'button' );
		if ( ! button ) {
			return;
		}
		if ( button.dataset.ask ) {
			var ask = document.getElementById( button.dataset.ask );
			asked = button;
			ask.hidden = ! ask.hidden;
			if ( ! ask.hidden ) {
				ask.scrollIntoView( { block: 'nearest' } );
				ask.querySelector( 'h2' ).focus();
			}
		} else if ( 'no' in button.dataset ) {
			button.closest( '.fv-ask' ).hidden = true;
			if ( asked ) {
				asked.focus();
			}
		} else if ( button.dataset.copy ) {
			copy( button );
		}
	} );

	// With the arrow keys every step is a "change". Then the button "Search" sends the filter, not the first step.
	var keys = false;
	box.addEventListener( 'keydown', function ( e ) {
		keys = true;
		if ( 'Enter' === e.key && 'ids[]' === e.target.name ) {
			e.preventDefault(); // It would load the page again, without the ticks.
		}
	} );
	box.addEventListener( 'pointerdown', function () {
		keys = false;
	} );

	box.addEventListener( 'change', function ( e ) {
		var el = e.target;
		if ( 'all' in el.dataset ) {
			box.querySelectorAll( 'input[name="ids[]"]' ).forEach( function ( one ) {
				one.checked = el.checked;
			} );
		}
		if ( ! ( 'send' in el.dataset ) ) {
			return;
		}
		if ( el.dataset.dates ) {
			var dates = el.form.querySelector( '.fv-dates' );
			var on    = el.value === el.dataset.dates;
			dates.hidden = ! on;
			dates.querySelectorAll( 'input' ).forEach( function ( one ) {
				one.disabled = ! on;
			} );
			if ( on ) {
				if ( ! keys ) {
					dates.querySelector( 'input' ).focus();
				}
				return; // First the dates, then "Search".
			}
		}
		if ( ! keys ) {
			el.form.submit();
		}
	} );

	var said = box.querySelector( '.fv-toast' );
	if ( said ) {
		leave( said, said.querySelector( '.fv-undo' ) ? 30000 : 10000 );
	}
}() );
