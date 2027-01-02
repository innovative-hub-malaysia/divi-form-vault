/**
 * Form Vault - a phone number with a country code in a Divi contact form, see includes/class-dfv-phone.php.
 *
 * The chosen country goes into a hidden field, and the website makes one text of both. Everything listens on the document,
 * because Divi replaces the form after every try. One list for all fields.
 *
 * @package FormVault
 */
( function () {
	'use strict';

	var pop, search, list, say;
	var open = null; // The button whose list is open.
	var shown = [];  // The countries in the list now.
	var at = 0;      // The marked one.
	var next = 0;    // See place().

	/** What the website says, in the button: all countries, and which come first. */
	function config( btn ) {
		if ( ! btn.fvConfig ) {
			btn.fvConfig = JSON.parse( btn.getAttribute( 'data-fv' ) );
			btn.fvConfig.all = btn.fvConfig.list.split( ';' ).map( function ( line, n ) {
				var c = line.split( '|' );
				return { code: c[ 0 ], name: c[ 1 ], dial: c[ 2 ], words: plain( c[ 1 ] + ' ' + c[ 3 ] ), n: n };
			} );
		}
		return btn.fvConfig;
	}

	function field( btn, what ) {
		return btn.parentNode.querySelector( what );
	}

	function find( btn, code ) {
		return config( btn ).all.filter( function ( c ) {
			return c.code === code;
		} )[ 0 ];
	}

	/** Small letters without accents. */
	function plain( text ) {
		return text.normalize( 'NFD' ).replace( /[\u0300-\u036f]/g, '' ).toLowerCase().trim();
	}

	/** The flag: 16 in a row, each 20 x 15. */
	function flag( el, c ) {
		el.style.backgroundPosition = -20 * ( c.n % 16 ) + 'px ' + -15 * Math.floor( c.n / 16 ) + 'px';
	}

	function choose( btn, c ) {
		field( btn, '.fv-phone-country' ).value = c.code;
		flag( btn.querySelector( '.fv-flag' ), c );
		btn.querySelector( '.fv-phone-dial' ).textContent = '+' + c.dial;
		btn.setAttribute( 'aria-label', config( btn ).code + ': ' + c.name + ' +' + c.dial );
		btn.hidden = false;
	}

	/** Show the buttons that are not there yet. */
	function start() {
		Array.prototype.forEach.call( document.querySelectorAll( '.fv-phone-code[hidden]' ), function ( btn ) {
			choose( btn, find( btn, field( btn, '.fv-phone-country' ).value || config( btn ).first[ 0 ] ) );
		} );
	}

	/** Make the list, once. */
	function build() {
		pop = document.createElement( 'div' );
		pop.className = 'fv-phone-pop';
		pop.setAttribute( 'role', 'dialog' );
		pop.innerHTML = '<input type="search" role="combobox" aria-expanded="true" aria-controls="fv-phone-list" aria-autocomplete="list" autocomplete="off" autocorrect="off" spellcheck="false"><ul id="fv-phone-list" role="listbox"></ul><div role="status"></div>';
		search = pop.firstChild;
		list = search.nextSibling;
		say = pop.lastChild;
		search.addEventListener( 'input', fill );
		search.addEventListener( 'keydown', keys );
		list.addEventListener( 'click', function ( e ) {
			var li = e.target.closest( 'li' );
			if ( li ) {
				take( shown[ Array.prototype.indexOf.call( list.children, li ) ] );
			}
		} );
		document.body.appendChild( pop );
	}

	/** The countries for the words in the search. Without words: first the ones of the website. */
	function fill() {
		var cfg = config( open );
		var word = plain( search.value );
		var dial = word.replace( /^(\+|00)\s*/, '' );
		var is = field( open, '.fv-phone-country' ).value;
		function rank( c ) {
			var first = cfg.first.indexOf( c.code );
			if ( ! word ) {
				return first < 0 ? cfg.first.length : first;
			}
			return c.code.toLowerCase() === word || c.dial === dial ? 0 : ( 0 === c.words.indexOf( word ) ? 1 : 2 );
		}
		shown = cfg.all.filter( function ( c ) {
			return ! word || c.words.indexOf( word ) >= 0 || c.code.toLowerCase() === word || ( dial && 0 === c.dial.indexOf( dial ) );
		} ).sort( function ( a, b ) {
			return rank( a ) - rank( b ) || a.n - b.n;
		} );
		list.textContent = '';
		shown.forEach( function ( c, n ) {
			var li = document.createElement( 'li' );
			li.id = 'fv-phone-' + n;
			li.setAttribute( 'role', 'option' );
			li.setAttribute( 'aria-selected', c.code === is );
			li.innerHTML = '<span class="fv-flag"></span><span></span><b></b>';
			flag( li.firstChild, c );
			li.childNodes[ 1 ].textContent = c.name;
			li.lastChild.textContent = '+' + c.dial;
			list.appendChild( li );
		} );
		say.textContent = shown.length ? '' : cfg.none;
		place(); // First its height, then the marked one can come into view.
		mark( word ? 0 : shown.map( function ( c ) {
			return c.code;
		} ).indexOf( is ) );
	}

	/** Mark one country and bring it into view. */
	function mark( n ) {
		var li = list.children[ at ];
		if ( li ) {
			li.classList.remove( 'fv-on' );
		}
		at = Math.max( 0, Math.min( n, shown.length - 1 ) );
		li = list.children[ at ];
		if ( ! li ) {
			search.removeAttribute( 'aria-activedescendant' );
			return;
		}
		li.classList.add( 'fv-on' );
		search.setAttribute( 'aria-activedescendant', li.id );
		if ( li.offsetTop < list.scrollTop ) {
			list.scrollTop = li.offsetTop;
		} else if ( li.offsetTop + li.offsetHeight > list.scrollTop + list.clientHeight ) {
			list.scrollTop = li.offsetTop + li.offsetHeight - list.clientHeight;
		}
	}

	/**
	 * Under the field or above it, always inside the part of the page that is seen. A phone with its keyboard open sees less.
	 * Again and again while the list is open: a page can move without telling it, such as under a menu that gets smaller.
	 */
	function place() {
		cancelAnimationFrame( next );
		if ( ! open ) {
			return;
		}
		next = requestAnimationFrame( place );
		var box = open.getBoundingClientRect();
		var v = window.visualViewport;
		var left = v ? v.offsetLeft : 0;
		var top = v ? v.offsetTop : 0;
		var right = left + ( v ? v.width : window.innerWidth );
		var bottom = top + ( v ? v.height : window.innerHeight );
		var under = bottom - box.bottom;
		var above = box.top - top;
		var up = under < 300 && above > under;
		pop.style.maxHeight = Math.max( 180, Math.min( 340, ( up ? above : under ) - 12 ) ) + 'px';
		var y = up ? box.top - 6 - pop.offsetHeight : box.bottom + 6;
		pop.style.top = Math.max( top + 6, Math.min( y, bottom - pop.offsetHeight - 6 ) ) + 'px';
		pop.style.left = Math.max( left + 8, Math.min( box.left, right - pop.offsetWidth - 8 ) ) + 'px';
	}

	function show( btn ) {
		if ( ! pop ) {
			build();
		}
		close();
		open = btn;
		// The colours of the field, when it has its own. Light text on a field that one can look through: dark on white here.
		var look = window.getComputedStyle( field( btn, 'input[type=text]' ) );
		var own = /^rgb\(/.test( look.backgroundColor );
		pop.style.fontFamily = look.fontFamily;
		pop.style.backgroundColor = own ? look.backgroundColor : '#fff';
		pop.style.color = own ? window.getComputedStyle( btn ).color : '#222';
		pop.setAttribute( 'aria-label', config( btn ).code );
		search.setAttribute( 'aria-label', config( btn ).search );
		search.placeholder = config( btn ).search;
		search.value = '';
		pop.hidden = false;
		btn.setAttribute( 'aria-expanded', 'true' );
		fill();
		search.focus( { preventScroll: true } );
	}

	function close( focus ) {
		var btn = open;
		if ( btn ) {
			open = null;
			pop.hidden = true;
			btn.setAttribute( 'aria-expanded', 'false' );
			if ( focus ) {
				focus.focus();
			}
		}
	}

	function take( c ) {
		if ( c ) {
			choose( open, c );
			close( field( open, 'input[type=text]' ) );
		}
	}

	function keys( e ) {
		var step = { ArrowDown: 1, ArrowUp: -1, PageDown: 6, PageUp: -6 }[ e.key ];
		if ( e.isComposing ) {
			return; // Still writing a Chinese or Japanese word.
		}
		if ( step ) {
			mark( at + step );
		} else if ( 'Enter' === e.key ) {
			take( shown[ at ] );
		} else if ( 'Escape' === e.key ) {
			close( open );
		} else if ( 'Tab' === e.key ) {
			close( e.shiftKey ? open : field( open, 'input[type=text]' ) );
		} else {
			return;
		}
		e.preventDefault();
		e.stopPropagation(); // Escape must not also close a popup around the form.
	}

	/** A number with +65: the button shows Singapore, and the number stays without the code. Two countries have it: nothing changes. */
	function number( input ) {
		var btn = field( input, '.fv-phone-code' );
		var digits = input.value.replace( /\D/g, '' );
		var is = field( btn, '.fv-phone-country' ).value;
		function same( n ) {
			return config( btn ).all.filter( function ( c ) {
				return c.dial === digits.slice( 0, n );
			} );
		}
		for ( var n = 3; n > 0 && /^\s*\+/.test( input.value ); n-- ) {
			var found = digits.length > n ? same( n ) : [];
			if ( found.length ) {
				var c = found.filter( function ( one ) {
					return one.code === is;
				} )[ 0 ] || ( 1 === found.length ? found[ 0 ] : null );
				if ( c ) {
					choose( btn, c );
					input.value = input.value.replace( new RegExp( '^(?:\\D*\\d){' + n + '}[\\s).-]*' ), '' );
				}
				return;
			}
		}
	}

	document.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest && e.target.closest( '.fv-phone-code' );
		if ( btn ) {
			if ( btn === open ) {
				close( btn );
			} else {
				show( btn );
			}
		}
	} );
	document.addEventListener( 'keydown', function ( e ) {
		var btn = 'ArrowDown' === e.key && e.target.closest && e.target.closest( '.fv-phone-code' );
		if ( btn ) {
			e.preventDefault();
			show( btn );
		}
	} );
	document.addEventListener( 'change', function ( e ) {
		if ( e.target.matches && e.target.matches( '.fv-phone input[type=text]' ) ) {
			number( e.target );
		}
	} );
	[ 'pointerdown', 'focusin', 'submit' ].forEach( function ( name ) {
		document.addEventListener( name, function ( e ) {
			start(); // Divi has made the form new.
			if ( open && ! pop.contains( e.target ) && ! open.contains( e.target ) ) {
				close();
			}
		}, true );
	} );
	start();
}() );
