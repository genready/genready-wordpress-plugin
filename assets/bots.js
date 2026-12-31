/**
 * The tab "AI bots": turn the check on and off, "I block this on purpose", and the pages of a bot.
 *
 * admin.js loads first and shares its helpers as window.genreadyAdmin.ui. After an action the page loads
 * again, because PHP writes the whole tab. The message of the action waits in sessionStorage and gets the
 * focus on the new page, so a screen reader says it.
 */
( function () {
	'use strict';

	var STORAGE_KEY = 'genreadyBotsResult';
	var wp = window.wp || {};
	var ui = ( window.genreadyAdmin || {} ).ui;
	var root = document.getElementById( 'genready-bots' );
	var __ = wp.i18n && wp.i18n.__ ? wp.i18n.__ : function ( text ) {
		return text;
	};

	if ( ! ui || ! root ) {
		return;
	}

	var result = root.querySelector( '[data-genready-field="result"]' );
	var ask = root.querySelector( '[data-genready-bots="ask"]' );
	var confirmBox = document.getElementById( 'genready-bots-confirm' );

	function buttons() {
		return Array.prototype.slice.call( root.querySelectorAll( '[data-genready-bots]' ) );
	}

	/** Show the message of the action that loaded this page. */
	function showStored() {
		var stored = null;
		try {
			stored = JSON.parse( window.sessionStorage.getItem( STORAGE_KEY ) );
			window.sessionStorage.removeItem( STORAGE_KEY );
		} catch ( error ) {
			stored = null; // The browser blocks the storage, or the value is not ours.
		}
		if ( stored && typeof stored.text === 'string' ) {
			ui.say( result, stored.text, [ 'warning', 'error' ].indexOf( stored.tone ) === -1 ? 'success' : stored.tone );
		}
	}

	/**
	 * Load the page again and show the message there.
	 *
	 * @param {string} text Plain text.
	 * @param {string} tone success, warning or error.
	 * @return {Promise|undefined} Stays open while the page loads, so the buttons stay disabled.
	 */
	function reload( text, tone ) {
		try {
			window.sessionStorage.setItem( STORAGE_KEY, JSON.stringify( { text: text, tone: tone } ) );
		} catch ( error ) {
			var link = ui.make( 'a', null, __( 'Load the page again to see the change', 'genready' ) );
			link.href = window.location.href;
			ui.say( result, text, tone, link );
			return undefined;
		}
		window.location.reload();
		return new Promise( function () {} );
	}

	/**
	 * @param {HTMLButtonElement} button Its attributes hold the action and the message.
	 * @return {Promise} Never fails.
	 */
	function run( button ) {
		var action = button.getAttribute( 'data-genready-bots' );
		var body = action === 'purpose' ? {
			key: button.getAttribute( 'data-genready-key' ),
			on: button.getAttribute( 'data-genready-on' ) === '1',
		} : undefined;
		return ui.call( 'POST', '/bots/' + action, body ).then( function ( answer ) {
			var notice = answer && typeof answer.notice === 'string' ? answer.notice : '';
			return reload( notice || button.getAttribute( 'data-genready-done' ), notice ? 'warning' : 'success' );
		} ).catch( function ( error ) {
			// The site answered and did not turn the check on. A check that was on can be off now.
			if ( action === 'on' && error && error.data && error.data.status ) {
				return reload( ui.errorText( error ), 'error' );
			}
			ui.showError( result, error );
			return undefined;
		} );
	}

	/** @param {boolean} open Whether the question shows. The focus goes with it. */
	function showConfirm( open ) {
		confirmBox.hidden = ! open;
		ask.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
		( open ? confirmBox : ask ).focus();
	}

	root.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '[data-genready-bots]' );
		if ( ! button ) {
			return;
		}
		var action = button.getAttribute( 'data-genready-bots' );
		if ( action === 'ask' ) {
			showConfirm( confirmBox.hidden );
		} else if ( action === 'cancel' ) {
			showConfirm( false );
		} else {
			ui.busy( button, function () {
				return run( button );
			}, buttons );
		}
	} );

	/**
	 * Show the pages of a bot, or a sentence when there is none. A page address comes from a stranger, so it is
	 * text and never a link.
	 *
	 * @param {HTMLElement} box    Where the pages go.
	 * @param {Object}      answer Answer of GET /bots/pages.
	 */
	function showPages( box, answer ) {
		var pages = answer && Array.isArray( answer.pages ) ? answer.pages : [];
		var list = ui.make( 'ul', 'genready-bots__page-list' );
		pages.forEach( function ( page ) {
			var item = ui.make( 'li' );
			item.appendChild( ui.make( 'code', null, page.page ) );
			[ page.last, page.seen, page.answer ].forEach( function ( text ) {
				if ( text ) {
					item.appendChild( ui.make( 'span', null, text ) );
				}
			} );
			list.appendChild( item );
		} );
		box.textContent = '';
		box.appendChild( pages.length ? list : ui.make( 'p', null, __( 'We have no page of this bot.', 'genready' ) ) );
		if ( answer && answer.note ) {
			box.appendChild( ui.make( 'p', 'genready-bots__quiet', answer.note ) );
		}
	}

	/**
	 * Load the pages when the owner opens a bot for the first time, and again after an error.
	 * The message stays at the bot: ui.say() would move the focus away from it.
	 */
	root.addEventListener( 'toggle', function ( event ) {
		var details = event.target;
		var bot = details.getAttribute( 'data-genready-pages' );
		if ( ! bot || ! details.open || details.getAttribute( 'data-genready-loaded' ) ) {
			return;
		}
		var box = details.querySelector( '[data-genready-field="pages"]' );
		details.setAttribute( 'data-genready-loaded', '1' );
		box.textContent = __( 'Loading…', 'genready' );
		ui.call( 'GET', '/bots/pages?bot=' + encodeURIComponent( bot ) ).then( function ( answer ) {
			showPages( box, answer );
		} ).catch( function ( error ) {
			details.removeAttribute( 'data-genready-loaded' );
			box.textContent = ui.errorText( error );
		} );
	}, true ); // "toggle" does not bubble.

	if ( confirmBox ) {
		confirmBox.addEventListener( 'keydown', function ( event ) {
			if ( event.key === 'Escape' ) {
				showConfirm( false );
			}
		} );
	}

	showStored();
}() );
