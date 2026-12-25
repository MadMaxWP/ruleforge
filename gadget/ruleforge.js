// a button on Special:AbuseFilter with the tips of https://ruleforge.toolforge.org/
// source: https://github.com/MadMaxWP/ruleforge
( function () {
	const page = mw.config.get( 'wgTitle' ).split( '/' );
	const box = document.getElementById( 'wpFilterRules' );
	if ( mw.config.get( 'wgCanonicalSpecialPageName' ) !== 'AbuseFilter' || page.length !== 2 || !box ) {
		return;
	}
	const id = /^\d+$/.test( page[ 1 ] ) ? page[ 1 ] : '';
	if ( !id && page[ 1 ] !== 'new' ) {
		return;
	}

	const tool = 'https://ruleforge.toolforge.org/';
	const wiki = mw.config.get( 'wgServerName' );
	const language = mw.config.get( 'wgUserLanguage' );
	const texts = {
		en: {
			check: 'Check with ruleforge',
			good: 'No problems found.',
			private: 'Private filters are not sent to ruleforge.',
			failed: 'ruleforge could not check this filter.',
			line: 'Line $1',
			open: 'Open in ruleforge'
		},
		hi: {
			check: 'ruleforge से जाँचें',
			good: 'कोई समस्या नहीं मिली।',
			private: 'निजी फ़िल्टर ruleforge को नहीं भेजे जाते।',
			failed: 'ruleforge यह फ़िल्टर नहीं जाँच सका।',
			line: 'पंक्ति $1',
			open: 'ruleforge में खोलें'
		}
	};
	const text = texts[ language ] || texts.en;

	function make( tag, content ) {
		const node = document.createElement( tag );
		node.textContent = content || '';
		return node;
	}

	// a box that was ticked when the page opened counts too, and no box at all counts as private
	function isPrivate() {
		const hidden = document.getElementsByName( 'wpFilterHidden' );
		return !hidden.length || [ 'wpFilterHidden', 'wpFilterProtected', 'wpFilterSuppressed' ].some(
			( name ) => Array.from( document.getElementsByName( name ) ).some( ( tick ) => tick.checked || tick.defaultChecked )
		);
	}

	if ( isPrivate() ) {
		return;
	}

	let codeMirror = null;
	mw.hook( 'ext.CodeMirror.ready' ).add( ( editor ) => {
		codeMirror = editor;
	} );

	function goTo( line, column ) {
		const place = box.value.split( '\n' ).slice( 0, line - 1 ).join( '\n' ).length + ( line > 1 ? 1 : 0 ) + column - 1;
		if ( box.offsetParent ) {
			box.focus();
			box.setSelectionRange( place, place );
		} else if ( document.getElementById( 'wpAceFilterEditor' ) && window.ace ) {
			const editor = window.ace.edit( 'wpAceFilterEditor' );
			editor.gotoLine( line, column - 1 );
			editor.focus();
		} else if ( codeMirror && codeMirror.textSelection ) {
			codeMirror.textSelection.setSelection( { start: place } );
			codeMirror.textSelection.scrollToCaretPosition();
		}
	}

	// a form without extra headers, so the browser doesn't ask first
	function ask( data ) {
		const body = new URLSearchParams( Object.assign( { action: 'check' }, data ) );
		return fetch( tool + 'api.php?uselang=' + encodeURIComponent( language ), { method: 'POST', body, credentials: 'omit' } )
			.then( ( response ) => response.json() )
			.then( ( answer ) => answer.problems || null, () => null );
	}

	function list( problems ) {
		const items = make( 'ul' );
		problems.forEach( ( problem ) => {
			const item = make( 'li' );
			const line = make( 'a', text.line.replace( '$1', problem.line ) );
			line.href = '#';
			line.addEventListener( 'click', ( event ) => {
				event.preventDefault();
				goTo( problem.line, problem.column );
			} );
			item.append( line, ': ' );
			// `code` in the texts
			problem.text.split( '`' ).forEach( ( part, i ) => item.append( i % 2 ? make( 'code', part ) : part ) );
			items.append( item );
		} );
		return items;
	}

	function start( saved ) {
		mw.loader.addStyleTag( `
			#ruleforge { margin-top: 8px; width: 90%; overflow-wrap: anywhere; }
			#ruleforge .oo-ui-messageWidget { max-width: none; padding: 8px 12px; }
			#ruleforge .oo-ui-messageWidget > .oo-ui-iconElement-icon { background-position: 0 9px; }
			#ruleforge ul { list-style: none; margin: 0; padding: 0; }
			#ruleforge li { margin: 0 0 4px; line-height: 1.5; }
			#ruleforge code { background: none; border: 0; padding: 0; color: inherit; }
		` );
		const button = new OO.ui.ButtonWidget( { label: text.check } );
		const results = make( 'div' );
		results.id = 'ruleforge';
		results.hidden = true;
		// after a failed save the box doesn't have the saved rules
		const before = saved && !document.querySelector( '#mw-content-text .cdx-message--error, #mw-content-text .errorbox' ) ? box.value.trim() : null;
		let shown = null;

		const count = ( problems ) => button.setLabel( text.check + ( problems ? ' (' + mw.language.convertNumber( problems.length ) + ')' : '' ) );

		function show( type, content ) {
			const inside = make( 'div' );
			inside.append( content );
			if ( id && type !== 'error' ) {
				const link = make( 'a', text.open );
				link.href = tool + 'check.php?' + new URLSearchParams( { wiki, id } );
				const more = make( 'div' );
				more.append( link );
				inside.append( more );
			}
			results.replaceChildren( new OO.ui.MessageWidget( { type, label: $( inside ) } ).$element[ 0 ] );
			results.hidden = false;
		}

		function showProblems( problems ) {
			count( problems );
			if ( !problems ) {
				show( 'error', text.failed );
			} else if ( !problems.length ) {
				show( 'success', text.good );
			} else {
				show( problems.some( ( problem ) => problem.level !== 'hint' ) ? 'warning' : 'notice', list( problems ) );
			}
		}

		button.on( 'click', () => {
			const rules = box.value.trim();
			if ( !results.hidden && shown === rules ) {
				results.hidden = true;
				return;
			}
			shown = rules;
			if ( isPrivate() ) {
				show( 'error', text.private );
			} else if ( rules === before ) {
				showProblems( saved );
			} else if ( rules ) {
				button.setDisabled( true );
				ask( { rules: box.value } ).then( ( problems ) => {
					button.setDisabled( false );
					showProblems( problems );
				} );
			}
		} );

		// the number is for the rules that were checked
		const changed = () => count( null );
		box.addEventListener( 'input', changed );
		mw.hook( 'ext.CodeMirror.input' ).add( changed );

		// next to the syntax check, or under the box where that isn't there
		const syntax = document.getElementById( 'mw-abusefilter-syntaxcheck' );
		if ( syntax ) {
			syntax.after( button.$element[ 0 ] );
			( document.getElementById( 'mw-abusefilter-syntaxresult' ) || syntax.parentNode ).after( results );
		} else {
			box.after( button.$element[ 0 ], results );
		}
		if ( saved ) {
			count( saved );
		}
	}

	// only the number goes out by itself, and the tool can't load a private filter.
	// the button comes when that worked, so the saved filter is surely public
	const ready = mw.loader.using( [ 'oojs-ui-core', 'mediawiki.language' ] );
	if ( !id ) {
		ready.then( () => start( null ) );
		return;
	}
	ask( { wiki, id } ).then( ( problems ) => problems && ready.then( () => start( problems ) ) );
}() );
