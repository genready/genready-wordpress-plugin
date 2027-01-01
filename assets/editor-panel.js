/**
 * The GenReady panel in the page settings of the block editor. It gives editor.js an empty element and the
 * state of the open post. editor.js draws the content.
 */
( function () {
	'use strict';

	var wp = window.wp || {};
	var data = window.genreadyEditor || {};
	// WordPress 6.5 has the panel in wp.editPost only. From 6.6 on it is in wp.editor.
	var Panel = ( wp.editor && wp.editor.PluginDocumentSettingPanel ) || ( wp.editPost && wp.editPost.PluginDocumentSettingPanel );

	if ( ! Panel || ! data.ui || ! wp.plugins || ! wp.element || ! wp.data ) {
		return;
	}

	var mounted = null;

	/** React calls this with the element, and with null when the person closes the panel. */
	function attach( node ) {
		if ( node ) {
			mounted = node;
			data.ui.mount( node );
		} else if ( mounted ) {
			data.ui.unmount( mounted );
			mounted = null;
		}
	}

	/** The saved state of the open post, not the unsaved one: the scan reads the public page. */
	function readPost( select ) {
		var editor = select( 'core/editor' );
		return {
			id: editor.getCurrentPostId(),
			status: editor.getCurrentPostAttribute( 'status' ),
			password: editor.getCurrentPostAttribute( 'password' ),
			modified: editor.getCurrentPostAttribute( 'modified_gmt' ),
			dirty: editor.isEditedPostDirty(),
		};
	}

	function GenReadyPanel() {
		var post = wp.data.useSelect( readPost, [] );
		// "Edit original" of a pattern opens another post in the same page. The score is not of that post.
		var same = Number( post.id ) === data.post;
		var open = data.statuses.indexOf( post.status ) !== -1 && ! post.password;
		var modified = Date.parse( post.modified + 'Z' ) / 1000;

		wp.element.useEffect( function () {
			if ( same ) {
				var facts = { open: open, dirty: post.dirty };
				if ( modified > 0 ) {
					facts.modified = modified;
				}
				data.ui.update( facts );
			}
		}, [ same, open, post.dirty, modified > 0 ? modified : 0 ] );

		return same ? wp.element.createElement( Panel, { name: 'genready', title: 'GenReady' }, wp.element.createElement( 'div', { ref: attach } ) ) : null;
	}

	wp.plugins.registerPlugin( 'genready', { render: GenReadyPanel } );
}() );
