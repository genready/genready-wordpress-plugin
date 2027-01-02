/**
 * GenReady in the editor: the last score of the open page, what changed since the scan before, a scan, its problems
 * and how to fix them.
 *
 * The same content shows in the box of the classic editor and in the panel of the block editor
 * (editor-panel.js). The state is in this script and not in the page: the block editor removes the panel
 * when a person closes it or clicks into the text. The scan goes on, and what was open is open again after that. Nothing here asks GenReady before a click, and nothing moves the focus away
 * from the text. Every text goes into the page as textContent.
 */
( function () {
	'use strict';

	var wp = window.wp || {};
	var data = window.genreadyEditor || {};
	var apiFetch = wp.apiFetch;
	var i18n = wp.i18n || {};
	var __ = i18n.__ || function ( text ) {
		return text;
	};
	var _n = i18n._n || function ( one, many, count ) {
		return count === 1 ? one : many;
	};
	var sprintf = i18n.sprintf || function ( format, value ) {
		return format.replace( /%[ds]/, value );
	};

	if ( ! apiFetch || ! data.ns || ! data.post ) {
		return;
	}

	var PRICING_URL = 'https://genready.ai/pricing';
	var POLL_MS = 5000;
	var POLL_LIMIT_MS = 180000;
	var UNSAVED_MS = 3000;
	var PLAN_CODES = [ 'PLAN_REQUIRED', 'DOMAIN_LIMIT_REACHED', 'CREDITS_EXHAUSTED' ];

	var state = {
		open: data.open === true,
		dirty: false,
		modified: Number( data.modified ) || 0,
		last: data.last || null,
		waiting: data.waiting || null, // A scan whose result nobody read yet.
		busy: false, // A scan runs.
		message: null, // The status line: { text, tone, wait, plans, account }.
		problems: null, // Null until they are loaded.
		problemsText: '', // What the list says instead of problems.
		loading: false,
		listOpen: false, // What was open when the editor removed the panel:
		stepsOpen: [], // the list, the "How to fix" of these problems (names),
		changesOpen: [], // and the lists of solved and new problems (labels).
		link: '',
	};
	var view = null; // The parts of the mounted panel.

	/* ---------- Page parts ---------- */

	function make( tag, className, text ) {
		var node = document.createElement( tag );
		if ( className ) {
			node.className = className;
		}
		if ( text !== undefined ) {
			node.textContent = String( text );
		}
		return node;
	}

	function makeButton( text, onClick ) {
		var button = make( 'button', 'button', text );
		button.type = 'button';
		button.addEventListener( 'click', onClick );
		return button;
	}

	function makeLink( text, href ) {
		var link = make( 'a', null, text );
		link.href = href;
		link.target = '_blank';
		link.rel = 'noopener noreferrer';
		return link;
	}

	/** Change a text only when it is new, so a screen reader does not hear it again. */
	function setText( node, text ) {
		if ( node.textContent !== text ) {
			node.textContent = text;
		}
	}

	function build( node ) {
		var parts = {
			node: node,
			root: make( 'div', 'genready-editor' ),
			score: make( 'p', 'genready-editor__score' ),
			number: make( 'strong', 'genready-editor__number' ),
			band: make( 'span' ),
			progress: make( 'div', 'genready-editor__progress' ),
			when: make( 'p', 'genready-editor__quiet' ),
			none: make( 'p', null, __( 'GenReady has not scanned this page yet.', 'genready' ) ),
			changed: make( 'p', 'genready-editor__note', __( 'You changed this page after the scan.', 'genready' ) ),
			waiting: make( 'div' ),
			started: make( 'p' ),
			unsaved: make( 'p', 'genready-editor__note', __( 'The scan reads the public page. Your unsaved changes are not in it.', 'genready' ) ),
			cost: make( 'p', 'genready-editor__quiet', data.connected ? __( 'Uses 1 API credit', 'genready' ) : __( 'Uses 1 of your 3 free scans a day', 'genready' ) ),
			closed: make( 'p', 'genready-editor__quiet', __( 'Publish this page first. GenReady can scan only public pages.', 'genready' ) ),
			status: make( 'div', 'genready-editor__status' ),
			list: make( 'details', 'genready-editor__problems' ),
			count: make( 'summary' ),
			problems: make( 'div' ),
			report: make( 'p' ),
			drawnMessage: null,
			drawnProblems: null,
			drawnProgress: null,
		};
		parts.scan = makeButton( __( 'Scan this page', 'genready' ), scan );
		parts.show = makeButton( __( 'Show the result', 'genready' ), showResult );
		parts.closed.id = 'genready-editor-closed';
		parts.status.setAttribute( 'role', 'status' );
		parts.score.append( parts.number, ' ', parts.band );
		parts.waiting.append( parts.started, parts.show );
		parts.list.append( parts.count, parts.problems );
		parts.list.open = state.listOpen;
		parts.list.addEventListener( 'toggle', loadProblems );
		parts.root.append( parts.score, parts.progress, parts.when, parts.none, parts.changed, parts.waiting, parts.unsaved, parts.scan, parts.cost, parts.closed, parts.status, parts.list, parts.report );
		node.textContent = '';
		node.appendChild( parts.root );
		return parts;
	}

	/* ---------- Draw ---------- */

	function countText( count ) {
		if ( typeof count !== 'number' ) {
			return __( 'Problems', 'genready' );
		}
		if ( count === 0 ) {
			return __( 'No problems', 'genready' );
		}
		/* translators: %d: number of problems of the page. */
		return sprintf( _n( '%d problem', '%d problems', count, 'genready' ), count );
	}

	function drawMessage() {
		var message = state.message;
		if ( view.drawnMessage === message ) {
			return;
		}
		view.drawnMessage = message;
		view.status.textContent = '';
		if ( ! message ) {
			return;
		}
		var line = make( 'p', 'genready-editor__message genready-editor__message--' + message.tone );
		if ( message.wait ) {
			var spinner = make( 'span', 'genready-editor__spinner' );
			spinner.setAttribute( 'aria-hidden', 'true' );
			line.appendChild( spinner );
		}
		line.append( message.text );
		if ( message.more ) {
			line.append( ' ', make( 'span', 'screen-reader-text', message.more ) ); // Others see it below the score.
		}
		view.status.appendChild( line );
		if ( message.plans ) {
			view.status.appendChild( make( 'p' ) ).appendChild( makeLink( __( 'See plans', 'genready' ), PRICING_URL ) );
		}
		if ( message.account ) {
			view.status.appendChild( make( 'p' ) ).appendChild( makeLink( __( 'Create a free account', 'genready' ), data.account ) );
		}
	}

	/** What changed since the scan before. The texts are from Progress.php. */
	function drawProgress( progress ) {
		var drawn = JSON.stringify( progress );
		if ( view.drawnProgress === drawn ) {
			return; // An open list stays open, also when the problems of the same scan load.
		}
		var focused = view.progress.contains( document.activeElement );
		view.drawnProgress = drawn;
		view.progress.textContent = '';
		if ( progress ) {
			fillProgress( progress );
		}
		if ( focused ) {
			( view.progress.querySelector( 'summary' ) || view.scan ).focus(); // The line under the focus went away.
		}
	}

	function fillProgress( progress ) {
		view.progress.appendChild( make( 'p', 'genready-editor__moved genready-editor__moved--' + progress.tone, progress.text ) );
		if ( progress.note ) {
			view.progress.appendChild( make( 'p', 'genready-editor__quiet', progress.note ) );
		}
		progress.lists.forEach( function ( list ) {
			var part = make( 'details' );
			var names = make( 'ul' );
			list.names.forEach( function ( name ) {
				names.appendChild( make( 'li', null, name ) );
			} );
			part.append( make( 'summary', null, list.label ), names );
			part.open = state.changesOpen.indexOf( list.label ) !== -1;
			view.progress.appendChild( part );
		} );
	}

	function problemItem( problem ) {
		var item = make( 'li', 'genready-editor__problem' );
		var tone = problem.verdict === 'fail' ? 'fail' : 'warn';
		item.append( make( 'span', 'genready-editor__verdict genready-editor__verdict--' + tone, problem.label ), make( 'strong', null, problem.name ) );
		if ( problem.reason ) {
			item.appendChild( make( 'p', null, problem.reason ) );
		}
		if ( problem.how ) {
			var how = make( 'details', 'genready-editor__how' );
			how.append( make( 'summary', null, __( 'How to fix', 'genready' ) ), make( 'p', null, problem.how ) );
			how.open = state.stepsOpen.indexOf( problem.name ) !== -1;
			how.genreadyName = problem.name;
			item.appendChild( how );
		}
		return item;
	}

	function drawProblems() {
		if ( ! state.problems || state.problems.length === 0 ) {
			view.drawnProblems = null;
			setText( view.problems, state.problems ? __( 'GenReady found no problems on this page.', 'genready' ) : state.problemsText );
			return;
		}
		if ( view.drawnProblems === state.problems ) {
			return; // An open "How to fix" stays open.
		}
		view.drawnProblems = state.problems;
		var list = make( 'ul' );
		state.problems.forEach( function ( problem ) {
			list.appendChild( problemItem( problem ) );
		} );
		view.problems.textContent = '';
		view.problems.appendChild( list );
	}

	function draw() {
		if ( ! view ) {
			return;
		}
		var last = state.last;
		var waiting = state.busy ? null : state.waiting;
		var progress = ( last && last.progress ) || null;
		view.score.hidden = view.when.hidden = view.list.hidden = ! last;
		view.progress.hidden = ! progress;
		drawProgress( progress );
		view.none.hidden = !! last || !! waiting;
		view.changed.hidden = ! last || ! last.at || state.modified <= last.at;
		if ( last ) {
			setText( view.number, String( last.score ) );
			setText( view.band, last.band );
			view.band.className = 'genready-editor__band ' + last.bandClass;
			/* translators: %s: date of the scan. */
			setText( view.when, last.when ? sprintf( __( 'Scanned on %s', 'genready' ), last.when ) : '' );
			setText( view.count, countText( last.problems ) );
			drawProblems();
		}
		if ( ! waiting && document.activeElement === view.show ) {
			view.scan.focus(); // The button under the focus goes away.
		}
		view.waiting.hidden = ! waiting;
		view.started.hidden = ! waiting || ! waiting.when;
		if ( waiting && waiting.when ) {
			/* translators: %s: date on which the person started the scan. */
			setText( view.started, sprintf( __( 'You started a scan on %s.', 'genready' ), waiting.when ) );
		}
		view.unsaved.hidden = ! state.dirty || ! state.open;
		view.scan.disabled = ! state.open;
		if ( state.open ) {
			view.scan.removeAttribute( 'aria-describedby' );
		} else {
			view.scan.setAttribute( 'aria-describedby', view.closed.id );
		}
		// Not "disabled" while a scan runs: the browser would take the focus away from the button.
		view.scan.setAttribute( 'aria-disabled', state.busy || ! state.open ? 'true' : 'false' );
		view.cost.hidden = ! state.open;
		view.closed.hidden = state.open;
		drawMessage();
		if ( state.link && ! view.report.firstChild ) {
			view.report.appendChild( makeLink( __( 'Open the full report', 'genready' ), state.link ) );
		}
		if ( view.report.firstChild && state.link ) {
			view.report.firstChild.href = state.link;
		}
		view.report.hidden = ! state.link;
	}

	function set( change ) {
		Object.assign( state, change );
		draw();
	}

	/* ---------- Scan ---------- */

	function errorMessage( error ) {
		var code = error && error.data && error.data.genready_code;
		return {
			text: error && typeof error.message === 'string' && error.message ? error.message : __( 'GenReady could not do this. Try again.', 'genready' ),
			tone: 'error',
			plans: PLAN_CODES.indexOf( code ) !== -1,
			account: ! data.connected && !! data.account && !! error && !! error.data && error.data.status === 429,
		};
	}

	function readReport( id ) {
		return apiFetch( { path: '/' + data.ns + '/editor/report?post=' + data.post + '&scan=' + encodeURIComponent( id ), method: 'GET' } );
	}

	/** Keep a complete answer. It is the newest scan of the page. */
	function keep( id, answer ) {
		return {
			last: Object.assign( {}, answer.last, { scan: id } ),
			problems: Array.isArray( answer.problems ) ? answer.problems : [],
			problemsText: '',
			stepsOpen: [],
			link: typeof answer.link === 'string' && /^https?:\/\//.test( answer.link ) ? answer.link : '',
		};
	}

	function stop( message, waiting ) {
		set( { busy: false, message: message, waiting: waiting || null } );
	}

	/** Ask for the result until it is there. When that fails, the button "Show the result" stays. */
	function poll( id, started ) {
		readReport( id ).then( function ( answer ) {
			if ( answer.state === 'complete' ) {
				state.changesOpen = []; // The lists of a new scan start closed.
				set( keep( id, answer ) );
				stop( { text: __( 'The scan is done.', 'genready' ), tone: 'success', more: answer.last.progress ? answer.last.progress.text : '' } );
			} else if ( answer.state !== 'pending' ) {
				stop( { text: answer.message, tone: 'error' } );
			} else if ( Date.now() - started >= POLL_LIMIT_MS ) {
				stop( { text: __( 'The scan is taking longer than usual.', 'genready' ), tone: 'warning' }, { scan: id } );
			} else {
				window.setTimeout( poll, POLL_MS, id, started );
			}
		} ).catch( function ( error ) {
			stop( errorMessage( error ), { scan: id } );
		} );
	}

	function start() {
		set( { busy: true, message: { text: __( 'Analyzing the page…', 'genready' ), tone: 'info', wait: true } } );
	}

	function scan() {
		if ( state.busy || ! state.open ) {
			return;
		}
		var before = state.waiting;
		start();
		apiFetch( { path: '/' + data.ns + '/editor/scan', method: 'POST', data: { post: data.post } } ).then( function ( answer ) {
			window.setTimeout( poll, POLL_MS, answer.scan, Date.now() );
		} ).catch( function ( error ) {
			stop( errorMessage( error ), before );
		} );
	}

	function showResult() {
		if ( ! state.busy && state.waiting ) {
			start();
			poll( state.waiting.scan, Date.now() );
		}
	}

	/** Load the problems of the last scan when a person opens the list. After an error, the next opening tries again. */
	function loadProblems() {
		if ( ! view || ! view.list.open || state.problems || state.loading || ! state.last ) {
			return;
		}
		var id = state.last.scan;
		set( { loading: true, problemsText: __( 'Loading…', 'genready' ) } );
		readReport( id ).then( function ( answer ) {
			if ( state.last.scan !== id ) {
				return {}; // A new scan ended in the meantime.
			}
			return answer.state === 'complete' ? keep( id, answer ) : { problemsText: answer.message || errorMessage().text };
		} ).catch( function ( error ) {
			return { problemsText: errorMessage( error ).text };
		} ).then( function ( change ) {
			set( Object.assign( { loading: false }, change ) );
		} );
	}

	/* ---------- For editor-panel.js, and the classic editor ---------- */

	data.ui = {
		mount: function ( node ) {
			view = build( node );
			draw();
		},
		unmount: function ( node ) {
			if ( view && view.node === node ) {
				state.listOpen = view.list.open;
				state.stepsOpen = Array.from( view.problems.querySelectorAll( 'details[open]' ), function ( how ) {
					return how.genreadyName;
				} );
				state.changesOpen = Array.from( view.progress.querySelectorAll( 'details[open] > summary' ), function ( label ) {
					return label.textContent;
				} );
				view = null;
				node.textContent = '';
			}
		},
		update: set,
	};

	var box = document.getElementById( 'genready-editor-box' );
	if ( box ) {
		data.ui.mount( box );
		window.setInterval( function () {
			var server = wp.autosave && wp.autosave.server;
			if ( server && typeof server.postChanged === 'function' ) {
				var dirty = server.postChanged() === true;
				if ( dirty !== state.dirty ) {
					set( { dirty: dirty } );
				}
			}
		}, UNSAVED_MS );
	}
}() );
