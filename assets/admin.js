( function () {
	'use strict';

	var apiFetch = window.wp && window.wp.apiFetch;
	var i18n = window.wp && window.wp.i18n;
	var __ = i18n ? i18n.__ : function ( s ) {
		return s;
	};
	var sprintf = i18n ? i18n.sprintf : function ( s ) {
		return s;
	};

	if ( ! apiFetch ) {
		return;
	}

	function $( selector, root ) {
		return ( root || document ).querySelector( selector );
	}

	function $all( selector, root ) {
		return Array.prototype.slice.call( ( root || document ).querySelectorAll( selector ) );
	}

	function el( tag, text, className ) {
		var node = document.createElement( tag );
		if ( text !== undefined && text !== null ) {
			node.textContent = text;
		}
		if ( className ) {
			node.className = className;
		}
		return node;
	}

	// Shows a message at the top of the page (text only).
	function message( text, type ) {
		var box = $( '.sekisho-message' );
		if ( ! box ) {
			return;
		}
		box.textContent = '';
		if ( ! text ) {
			return;
		}
		var notice = el( 'div', null, 'notice inline notice-' + ( type || 'info' ) );
		notice.appendChild( el( 'p', text ) );
		box.appendChild( notice );
	}

	function errorText( error ) {
		if ( error && error.message ) {
			return error.message;
		}
		return __( 'The request failed.', 'sekisho' );
	}

	function busy( button, on ) {
		if ( button ) {
			button.disabled = !! on;
			button.setAttribute( 'aria-busy', on ? 'true' : 'false' );
		}
	}

	function reload() {
		window.location.reload();
	}

	// Slot actions: observe, enforce, promote, discard, back_to_observe, rollback, off, pause, resume, mode.
	$all( '[data-sekisho-action]' ).forEach( function ( button ) {
		button.addEventListener( 'click', function () {
			var confirmText = button.getAttribute( 'data-confirm' );
			if ( confirmText && ! window.confirm( confirmText ) ) {
				return;
			}
			var body = { action: button.getAttribute( 'data-sekisho-action' ) };
			[ 'rev', 'slot', 'mode' ].forEach( function ( key ) {
				var value = button.getAttribute( 'data-' + key );
				if ( value !== null ) {
					body[ key ] = key === 'rev' ? parseInt( value, 10 ) : value;
				}
			} );
			// A value chosen next to the button (how long reports from visitors stay on).
			var hours = button.getAttribute( 'data-hours-from' );
			if ( hours && document.getElementById( hours ) ) {
				body.hours = parseInt( document.getElementById( hours ).value, 10 );
			}
			busy( button, true );
			apiFetch( { path: '/sekisho/v1/slots', method: 'POST', data: body } )
				.then( reload )
				.catch( function ( error ) {
					busy( button, false );
					message( errorText( error ), 'error' );
				} );
		} );
	} );

	// Self-check.
	$all( '[data-sekisho-check]' ).forEach( function ( button ) {
		button.addEventListener( 'click', function () {
			busy( button, true );
			message( __( 'Running the self-check…', 'sekisho' ), 'info' );
			apiFetch( { path: '/sekisho/v1/check', method: 'POST' } )
				.then( reload )
				.catch( function ( error ) {
					busy( button, false );
					message( errorText( error ), 'error' );
				} );
		} );
	} );

	// Decisions on the Reports tab.
	$all( '.sekisho-decide' ).forEach( function ( box ) {
		$all( 'button[data-decision]', box ).forEach( function ( button ) {
			button.addEventListener( 'click', function () {
				var note = $( '.sekisho-note', box );
				busy( button, true );
				apiFetch( {
					path: '/sekisho/v1/decisions',
					method: 'POST',
					data: {
						directive: box.getAttribute( 'data-directive' ),
						source: box.getAttribute( 'data-source' ),
						decision: button.getAttribute( 'data-decision' ),
						bundle: button.getAttribute( 'data-bundle' ) || '',
						note: note ? note.value : '',
					},
				} )
					.then( reload )
					.catch( function ( error ) {
						busy( button, false );
						message( errorText( error ), 'error' );
						if ( note ) {
							note.focus();
						}
					} );
			} );
		} );
	} );

	// Policy editor.
	var editor = $( '.sekisho-editor' );
	if ( editor ) {
		var view = 'structured';

		$all( '[data-sekisho-view]', editor ).forEach( function ( button ) {
			button.addEventListener( 'click', function () {
				view = button.getAttribute( 'data-sekisho-view' );
				$( '.sekisho-structured', editor ).hidden = view !== 'structured';
				$( '.sekisho-raw', editor ).hidden = view !== 'raw';
				$all( '[data-sekisho-view]', editor ).forEach( function ( other ) {
					other.setAttribute( 'aria-pressed', other === button ? 'true' : 'false' );
				} );
			} );
		} );

		var sourceRow = function () {
			var tr = el( 'tr', null, 'sekisho-source-row' );
			var td1 = el( 'td' );
			var value = el( 'input', null, 'sekisho-source-value code' );
			value.type = 'text';
			value.setAttribute( 'aria-label', __( 'Source', 'sekisho' ) );
			value.placeholder = 'https://example.com';
			td1.appendChild( value );
			var td2 = el( 'td' );
			var note = el( 'input', null, 'sekisho-source-note regular-text' );
			note.type = 'text';
			note.setAttribute( 'aria-label', __( 'Note', 'sekisho' ) );
			td2.appendChild( note );
			var td3 = el( 'td' );
			var remove = el( 'button', __( 'Remove', 'sekisho' ), 'button-link button-link-delete sekisho-remove-source' );
			remove.type = 'button';
			td3.appendChild( remove );
			tr.appendChild( td1 );
			tr.appendChild( td2 );
			tr.appendChild( td3 );
			return tr;
		};

		editor.addEventListener( 'click', function ( event ) {
			var target = event.target;
			if ( target.classList.contains( 'sekisho-remove-source' ) ) {
				target.closest( 'tr' ).remove();
			} else if ( target.classList.contains( 'sekisho-remove-directive' ) ) {
				var fieldset = target.closest( 'fieldset' );
				var select = $( '#sekisho-add-directive' );
				if ( select ) {
					select.appendChild( new Option( fieldset.getAttribute( 'data-directive' ), fieldset.getAttribute( 'data-directive' ) ) );
				}
				fieldset.remove();
			} else if ( target.classList.contains( 'sekisho-add-source' ) ) {
				var body = $( 'tbody', target.closest( 'fieldset' ) );
				var row = sourceRow();
				body.appendChild( row );
				$( '.sekisho-source-value', row ).focus();
			}
		} );

		var addDirective = $( '#sekisho-add-directive-button' );
		if ( addDirective ) {
			addDirective.addEventListener( 'click', function () {
				var select = $( '#sekisho-add-directive' );
				var name = select.value;
				if ( ! name ) {
					return;
				}
				var fieldset = el( 'fieldset', null, 'sekisho-directive' );
				fieldset.setAttribute( 'data-directive', name );
				var legend = el( 'legend' );
				legend.appendChild( el( 'code', name ) );
				var remove = el( 'button', __( 'Remove directive', 'sekisho' ), 'button-link button-link-delete sekisho-remove-directive' );
				remove.type = 'button';
				legend.appendChild( remove );
				fieldset.appendChild( legend );
				if ( name !== 'upgrade-insecure-requests' ) {
					var table = el( 'table', null, 'widefat sekisho-source-list' );
					var tbody = el( 'tbody' );
					tbody.appendChild( sourceRow() );
					table.appendChild( tbody );
					fieldset.appendChild( table );
					var p = el( 'p' );
					var add = el( 'button', __( 'Add source', 'sekisho' ), 'button button-small sekisho-add-source' );
					add.type = 'button';
					p.appendChild( add );
					fieldset.appendChild( p );
				}
				select.closest( 'p' ).before( fieldset );
				select.remove( select.selectedIndex );
				var first = $( '.sekisho-source-value', fieldset );
				if ( first ) {
					first.focus();
				}
			} );
		}

		var collect = function () {
			var policy = {};
			$all( '.sekisho-directive', editor ).forEach( function ( fieldset ) {
				var name = fieldset.getAttribute( 'data-directive' );
				policy[ name ] = [];
				$all( '.sekisho-source-row', fieldset ).forEach( function ( row ) {
					var value = $( '.sekisho-source-value', row ).value.trim();
					if ( value ) {
						policy[ name ].push( { value: value, note: $( '.sekisho-source-note', row ).value } );
					}
				} );
			} );
			return policy;
		};

		var showErrors = function ( text ) {
			var box = $( '.sekisho-errors', editor );
			box.textContent = '';
			if ( text ) {
				box.appendChild( el( 'p', text ) );
				box.scrollIntoView( { block: 'nearest' } );
			}
		};

		$( '#sekisho-save-policy' ).addEventListener( 'click', function () {
			var button = this;
			var trial = $( '#sekisho-trial-first' );
			var body = {
				note: $( '#sekisho-revision-note' ).value,
				target: trial && trial.checked ? 'candidate' : 'auto',
			};
			if ( view === 'raw' ) {
				body.raw = $( '#sekisho-raw-text' ).value;
			} else {
				body.policy = collect();
			}
			busy( button, true );
			showErrors( '' );
			apiFetch( { path: '/sekisho/v1/policy', method: 'POST', data: body } )
				.then( reload )
				.catch( function ( error ) {
					busy( button, false );
					showErrors( errorText( error ) );
				} );
		} );
	}

	// Revision diff.
	var diffButton = $( '#sekisho-diff-button' );
	if ( diffButton ) {
		diffButton.addEventListener( 'click', function () {
			var out = $( '#sekisho-diff-output' );
			var from = $( '#sekisho-diff-from' ).value;
			var to = $( '#sekisho-diff-to' ).value;
			apiFetch( { path: '/sekisho/v1/revisions?from=' + encodeURIComponent( from ) + '&to=' + encodeURIComponent( to ) } )
				.then( function ( result ) {
					out.textContent = '';
					var box = el( 'div', null, 'sekisho-diff sekisho-code' );
					var names = Object.keys( result.diff || {} );
					if ( ! names.length ) {
						box.appendChild( el( 'div', __( 'No difference in directives or sources.', 'sekisho' ) ) );
					}
					names.forEach( function ( name ) {
						var change = result.diff[ name ];
						box.appendChild( el( 'div', name + ' (' + change.status + ')' ) );
						change.removed.forEach( function ( source ) {
							var line = el( 'div' );
							line.appendChild( el( 'del', '  - ' + source ) );
							box.appendChild( line );
						} );
						change.added.forEach( function ( source ) {
							var line = el( 'div' );
							line.appendChild( el( 'ins', '  + ' + source ) );
							box.appendChild( line );
						} );
					} );
					var labels = {
						same: __( 'No change in what is allowed.', 'sekisho' ),
						loosen: __( 'Loosening: only adds sources.', 'sekisho' ),
						tighten: __( 'Tightening: removes or restricts sources.', 'sekisho' ),
					};
					box.appendChild( el( 'div', labels[ result.change ] || result.change ) );
					out.appendChild( box );
				} )
				.catch( function ( error ) {
					message( errorText( error ), 'error' );
				} );
		} );
	}

	// Export.
	var exportOutput = $( '#sekisho-export-output' );
	if ( exportOutput ) {
		var current = { text: '', filename: 'sekisho.txt' };
		var refresh = function () {
			var format = $( '#sekisho-export-format' ).value;
			$all( '.sekisho-instructions' ).forEach( function ( box ) {
				box.hidden = box.getAttribute( 'data-format' ) !== format;
			} );
			$all( '.sekisho-only-apache' ).forEach( function ( label ) {
				label.hidden = format !== 'apache';
			} );
			var query = [
				'format=' + encodeURIComponent( format ),
				'slot=' + encodeURIComponent( $( '#sekisho-export-slot' ).value ),
				'reporting=' + ( $( '#sekisho-export-reporting' ).checked ? '1' : '0' ),
				'exclude_admin=' + ( $( '#sekisho-export-admin' ).checked ? '1' : '0' ),
			].join( '&' );
			apiFetch( { path: '/sekisho/v1/export?' + query } )
				.then( function ( result ) {
					current = result;
					exportOutput.textContent = result.text;
				} )
				.catch( function ( error ) {
					exportOutput.textContent = errorText( error );
				} );
		};
		[ '#sekisho-export-format', '#sekisho-export-slot', '#sekisho-export-reporting', '#sekisho-export-admin' ].forEach( function ( selector ) {
			$( selector ).addEventListener( 'change', refresh );
		} );
		refresh();

		var offerServerMode = function () {
			var format = $( '#sekisho-export-format' ).value;
			var box = $( '.sekisho-switch-mode' );
			if ( box && ( format === 'apache' || format === 'nginx' || format === 'header' ) ) {
				box.hidden = false;
			}
		};

		$( '#sekisho-export-copy' ).addEventListener( 'click', function () {
			var done = function () {
				message( __( 'Copied.', 'sekisho' ), 'success' );
				offerServerMode();
			};
			if ( navigator.clipboard && window.isSecureContext ) {
				navigator.clipboard.writeText( current.text ).then( done, function () {
					message( __( 'Copying failed. Select the text and copy it by hand.', 'sekisho' ), 'error' );
				} );
			} else {
				var range = document.createRange();
				range.selectNodeContents( exportOutput );
				var selection = window.getSelection();
				selection.removeAllRanges();
				selection.addRange( range );
				try {
					document.execCommand( 'copy' );
					done();
				} catch ( e ) {
					message( __( 'Copying failed. Select the text and copy it by hand.', 'sekisho' ), 'error' );
				}
			}
		} );

		$( '#sekisho-export-download' ).addEventListener( 'click', function () {
			var type = current.filename && /\.json$/.test( current.filename ) ? 'application/json' : 'text/plain';
			var blob = new Blob( [ current.text ], { type: type } );
			var link = document.createElement( 'a' );
			link.href = URL.createObjectURL( blob );
			link.download = current.filename || 'sekisho.txt';
			document.body.appendChild( link );
			link.click();
			window.setTimeout( function () {
				URL.revokeObjectURL( link.href );
				link.remove();
			}, 0 );
			offerServerMode();
		} );
	}

	// Import.
	var importButton = $( '#sekisho-import-button' );
	if ( importButton ) {
		$( '#sekisho-import-file' ).addEventListener( 'change', function () {
			var file = this.files && this.files[ 0 ];
			if ( ! file ) {
				return;
			}
			var reader = new FileReader();
			reader.onload = function () {
				$( '#sekisho-import-text' ).value = String( reader.result || '' );
			};
			reader.readAsText( file );
		} );
		importButton.addEventListener( 'click', function () {
			var text = $( '#sekisho-import-text' ).value;
			if ( ! text.trim() ) {
				message( __( 'Choose a file or paste the JSON first.', 'sekisho' ), 'error' );
				return;
			}
			busy( importButton, true );
			apiFetch( { path: '/sekisho/v1/policy', method: 'POST', data: { import: text } } )
				.then( function ( result ) {
					/* translators: %d: revision id. */
					message( sprintf( __( 'Imported as candidate revision %d.', 'sekisho' ), result.rev ), 'success' );
					window.setTimeout( reload, 800 );
				} )
				.catch( function ( error ) {
					busy( importButton, false );
					message( errorText( error ), 'error' );
				} );
		} );
	}
}() );
