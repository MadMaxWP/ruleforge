// shows the tips of https://ruleforge.toolforge.org/ under the rules of a public abuse filter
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
			check: 'Check the rules in the box',
			sends: 'This sends the rules to ruleforge.toolforge.org.',
			good: 'No problems found.',
			private: 'Private filters are not sent to ruleforge.',
			failed: 'ruleforge could not check this filter.',
			line: 'Line $1',
			open: 'Open in ruleforge'
		},
		hi: {
			check: 'बॉक्स में लिखे नियम जाँचें',
			sends: 'इससे नियम ruleforge.toolforge.org को भेजे जाते हैं।',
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

	const results = make( 'div' );

	function show( problems ) {
		results.textContent = '';
		if ( !problems.length ) {
			results.append( make( 'p', text.good ) );
			return;
		}
		const list = make( 'ul' );
		problems.forEach( ( problem ) => {
			const item = make( 'li' );
			const line = make( 'a', text.line.replace( '$1', problem.line ) );
			line.href = '#wpFilterRules';
			line.addEventListener( 'click', ( event ) => {
				event.preventDefault();
				goTo( problem.line, problem.column );
			} );
			item.append( line, ': ' );
			// `code` in the texts
			problem.text.split( '`' ).forEach( ( part, i ) => item.append( i % 2 ? make( 'code', part ) : part ) );
			list.append( item );
		} );
		results.append( list );
	}

	// a form without extra headers, so the browser doesn't ask first
	function ask( data ) {
		const body = new URLSearchParams( Object.assign( { action: 'check' }, data ) );
		return fetch( tool + 'api.php?uselang=' + encodeURIComponent( language ), { method: 'POST', body, credentials: 'omit' } )
			.then( ( response ) => response.json() )
			.then( ( answer ) => {
				if ( answer.problems ) {
					show( answer.problems );
					return true;
				}
				results.replaceChildren( make( 'p', text.failed ) );
				return false;
			} )
			.catch( () => {
				results.replaceChildren( make( 'p', text.failed ) );
				return false;
			} );
	}

	const panel = make( 'div' );
	panel.id = 'ruleforge';
	panel.append( make( 'h3', 'ruleforge' ), results );
	( box.closest( '.oo-ui-fieldLayout' ) || box ).after( panel );

	if ( isPrivate() ) {
		results.append( make( 'p', text.private ) );
		return;
	}

	function addButton() {
		if ( box.readOnly ) {
			return;
		}
		const button = make( 'button', text.check );
		button.type = 'button';
		button.title = text.sends;
		button.addEventListener( 'click', () => {
			if ( isPrivate() ) {
				results.replaceChildren( make( 'p', text.private ) );
			} else if ( box.value.trim() ) {
				button.disabled = true;
				ask( { rules: box.value } ).then( () => {
					button.disabled = false;
				} );
			}
		} );
		panel.append( button );
	}

	if ( !id ) {
		addButton();
		return;
	}
	const link = make( 'a', text.open );
	link.href = tool + 'check.php?' + new URLSearchParams( { wiki, id } );
	const more = make( 'p' );
	more.append( link );
	panel.append( more );
	// only the number goes out by itself, and the tool can't load a private filter.
	// the button comes when that worked, so the saved filter is surely public
	ask( { wiki, id } ).then( ( loaded ) => loaded && addButton() );
}() );
