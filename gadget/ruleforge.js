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
		if ( editor.textSelection && editor.view && editor.view.dom.closest( '#wpCodeMirrorFilterEditor' ) ) {
			codeMirror = editor;
		}
	} );

	const opened = box.value.trim();
	const isPlain = () => box.offsetParent !== null;
	// the hidden box is a bit behind while someone types in codemirror
	const current = () => codeMirror && !isPlain() ? codeMirror.textSelection.getContents() : box.value;

	// how far down a place is, with the wrapped lines
	function heightTo( place ) {
		const copy = box.cloneNode();
		const style = getComputedStyle( box );
		copy.removeAttribute( 'id' );
		copy.value = box.value.slice( 0, place );
		Object.assign( copy.style, {
			position: 'absolute', visibility: 'hidden', boxSizing: 'border-box', width: box.offsetWidth + 'px', height: '0', minHeight: '0',
			font: style.font, padding: style.padding, border: style.border, whiteSpace: style.whiteSpace,
			overflowY: box.scrollHeight > box.clientHeight ? 'scroll' : 'hidden'
		} );
		box.after( copy );
		const height = copy.scrollHeight;
		copy.remove();
		return height;
	}

	function goTo( from, to ) {
		let shown = box;
		if ( isPlain() ) {
			box.focus();
			box.setSelectionRange( from, to );
			box.scrollTop = heightTo( from ) - box.clientHeight / 2;
		} else if ( codeMirror ) {
			// first only the start, a long piece would scroll to its end
			codeMirror.textSelection.setSelection( { start: from } );
			codeMirror.textSelection.scrollToCaretPosition();
			codeMirror.textSelection.setSelection( { start: from, end: to } );
			shown = codeMirror.view.dom;
		} else if ( document.getElementById( 'wpAceFilterEditor' ) && window.ace ) {
			const editor = window.ace.edit( 'wpAceFilterEditor' );
			const text = editor.session.getDocument();
			const start = text.indexToPosition( from );
			editor.selection.setRange( { start, end: text.indexToPosition( to ) } );
			editor.scrollToLine( start.row, true );
			editor.focus();
			shown = editor.container;
		}
		shown.scrollIntoView( { block: 'nearest' } );
	}

	// a form without extra headers, so the browser doesn't ask first
	function ask( data ) {
		const body = new URLSearchParams( Object.assign( { action: 'check' }, data ) );
		return fetch( tool + 'api.php?uselang=' + encodeURIComponent( language ), { method: 'POST', body, credentials: 'omit' } )
			.then( ( response ) => response.json() )
			.then( ( answer ) => answer.problems || null, () => null );
	}

	// line and column of a tip as places in the text, the tool counts an emoji as one letter
	function place( problem, rules ) {
		const lines = rules.split( '\n' );
		const before = lines.slice( 0, problem.line - 1 ).join( '\n' ) + ( problem.line > 1 ? '\n' : '' );
		const from = before.length + Array.from( lines[ problem.line - 1 ] || '' ).slice( 0, problem.column - 1 ).join( '' ).length;
		return { from, to: from + Array.from( rules.slice( from ) ).slice( 0, problem.length || 1 ).join( '' ).length };
	}

	// the tips move along when something above them changes
	function move( places, before, after ) {
		const most = Math.min( before.length, after.length );
		let same = 0;
		while ( same < most && before[ same ] === after[ same ] ) {
			same++;
		}
		let end = 0;
		while ( end < most - same && before[ before.length - 1 - end ] === after[ after.length - 1 - end ] ) {
			end++;
		}
		const more = after.length - before.length;
		places.forEach( ( spot ) => {
			if ( spot.from >= before.length - end ) {
				spot.from += more;
				spot.to += more;
			} else if ( spot.to > same ) {
				spot.from = Math.min( spot.from, same );
				spot.to = Math.max( spot.from, spot.to >= before.length - end ? spot.to + more : after.length - end );
			}
			spot.link.textContent = text.line.replace( '$1', after.slice( 0, spot.from ).split( '\n' ).length );
		} );
	}

	function list( problems, places ) {
		const items = make( 'ul' );
		problems.forEach( ( problem, i ) => {
			const item = make( 'li' );
			const line = make( 'a', text.line.replace( '$1', problem.line ) );
			line.href = '#';
			line.addEventListener( 'click', ( event ) => {
				event.preventDefault();
				goTo( places[ i ].from, places[ i ].to );
			} );
			places[ i ].link = line;
			item.append( line, ': ' );
			// `code` in the texts
			problem.text.split( '`' ).forEach( ( part, j ) => item.append( j % 2 ? make( 'code', part ) : part ) );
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
		const before = saved && !document.querySelector( '#mw-content-text .cdx-message--error, #mw-content-text .errorbox' ) ? opened : null;
		let shown = null;
		let places = [];
		let checked = '';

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

		function showProblems( problems, rules ) {
			count( problems );
			checked = rules;
			places = ( problems || [] ).map( ( problem ) => place( problem, rules ) );
			if ( !problems ) {
				show( 'error', text.failed );
			} else if ( !problems.length ) {
				show( 'success', text.good );
			} else {
				show( problems.some( ( problem ) => problem.level !== 'hint' ) ? 'warning' : 'notice', list( problems, places ) );
			}
		}

		button.on( 'click', () => {
			const whole = current();
			const rules = whole.trim();
			if ( !results.hidden && shown === rules ) {
				results.hidden = true;
				return;
			}
			shown = rules;
			if ( isPrivate() ) {
				show( 'error', text.private );
			} else if ( rules === before ) {
				showProblems( saved, whole );
			} else if ( rules ) {
				button.setDisabled( true );
				ask( { rules: whole, wiki } ).then( ( problems ) => {
					button.setDisabled( false );
					showProblems( problems, whole );
					changed();
				} );
			}
		} );

		// the number is for the rules that were checked
		function changed() {
			const now = current();
			if ( now !== checked && places.length ) {
				move( places, checked, now );
				checked = now;
			}
			if ( now.trim() !== shown ) {
				count( null );
			}
		}
		box.addEventListener( 'input', changed );
		mw.hook( 'ext.CodeMirror.input' ).add( () => codeMirror && changed() );

		// next to the syntax check, or under the box where that isn't there
		const syntax = document.getElementById( 'mw-abusefilter-syntaxcheck' );
		if ( syntax ) {
			syntax.after( button.$element[ 0 ] );
			( document.getElementById( 'mw-abusefilter-syntaxresult' ) || syntax.parentNode ).after( results );
		} else {
			button.$element[ 0 ].style.marginTop = '8px';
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
