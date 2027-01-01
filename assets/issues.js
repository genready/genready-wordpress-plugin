/**
 * The tab "Site issues": the pages of a problem, and "Refresh".
 *
 * admin.js loads first and shares its helpers as window.genreadyAdmin.ui.
 */
( function () {
	'use strict';

	var wp = window.wp || {};
	var ui = ( window.genreadyAdmin || {} ).ui;
	var root = document.getElementById( 'genready-issues' );
	var __ = wp.i18n && wp.i18n.__ ? wp.i18n.__ : function ( text ) {
		return text;
	};

	if ( ! ui || ! root ) {
		return;
	}

	function makeLink( text, href ) {
		var link = ui.make( 'a', null, text );
		link.href = href;
		link.target = '_blank';
		link.rel = 'noopener noreferrer';
		return link;
	}

	/**
	 * Every address comes from the site scan, so each one is text, and the link only when our route gave one.
	 *
	 * @param {HTMLElement} box    Where the pages go.
	 * @param {Object}      answer Answer of GET /issues/pages.
	 */
	function showPages( box, answer ) {
		var pages = answer && Array.isArray( answer.pages ) ? answer.pages : [];
		var list = ui.make( 'ul', 'genready-issues__pages' );
		pages.forEach( function ( page ) {
			var item = ui.make( 'li' );
			item.appendChild( page.url ? makeLink( page.name, page.url ) : ui.make( 'span', null, page.name ) );
			if ( page.edit ) {
				var edit = makeLink( __( 'Edit', 'genready' ), page.edit );
				edit.appendChild( ui.make( 'span', 'screen-reader-text', ' ' + page.name ) );
				item.appendChild( edit );
			}
			list.appendChild( item );
		} );
		box.textContent = '';
		box.appendChild( list );
		if ( answer && answer.note ) {
			box.appendChild( ui.make( 'p', 'description', answer.note ) );
		}
	}

	/** Load the pages when a person opens a problem for the first time, and again after an error. */
	root.addEventListener( 'toggle', function ( event ) {
		var details = event.target;
		var issue = details.getAttribute( 'data-genready-issue' );
		if ( ! issue || ! details.open || details.getAttribute( 'data-genready-loaded' ) ) {
			return;
		}
		var box = details.querySelector( '[data-genready-field="pages"]' );
		details.setAttribute( 'data-genready-loaded', '1' );
		box.textContent = __( 'Loading…', 'genready' );
		ui.call( 'GET', '/issues/pages?issue=' + encodeURIComponent( issue ) ).then( function ( answer ) {
			showPages( box, answer );
		} ).catch( function ( error ) {
			details.removeAttribute( 'data-genready-loaded' );
			box.textContent = ui.errorText( error );
		} );
	}, true ); // "toggle" does not bubble.

	root.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '[data-genready-issues="refresh"]' );
		if ( ! button ) {
			return;
		}
		ui.busy( button, function () {
			return ui.call( 'POST', '/issues/refresh' ).then( function () {
				window.location.reload();
				return new Promise( function () {} ); // The button stays disabled while the page loads.
			} ).catch( function ( error ) {
				ui.showError( root.querySelector( '[data-genready-field="result"]' ), error );
			} );
		} );
	} );
}() );
