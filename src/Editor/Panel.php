<?php
/**
 * The GenReady panel in the editor.
 *
 * @package GenReady
 */

namespace GenReady\Editor;

use GenReady\Admin\Page;
use GenReady\Admin\Rest;
use GenReady\Connection\TokenStore;

defined( 'ABSPATH' ) || exit;

/**
 * Loads the panel in the block editor and the box in the classic editor, for
 * administrators and for posts with a public page. The first data comes from
 * the database: to open an editor makes no request to GenReady.
 */
final class Panel {
	/** Script, style and box of the content that both editors show. */
	const HANDLE = 'genready-editor';

	/**
	 * Token storage.
	 *
	 * @var TokenStore
	 */
	private $store;
	/**
	 * Reads the newest scan of a post.
	 *
	 * @var EditorRest
	 */
	private $rest;

	/**
	 * Build the panel.
	 *
	 * @param TokenStore $store Token storage.
	 * @param EditorRest $rest  Reads the newest scan of a post.
	 */
	public function __construct( TokenStore $store, EditorRest $rest ) {
		$this->store = $store;
		$this->rest  = $rest;
	}

	/**
	 * Register the hooks.
	 */
	public function register(): void {
		add_action( 'enqueue_block_editor_assets', array( $this, 'block_editor' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'classic_editor' ) );
		add_action( 'add_meta_boxes', array( $this, 'add_box' ), 10, 2 );
	}

	/**
	 * Load the panel of the block editor. The hook also runs in the site editor and for the widgets, which get nothing.
	 */
	public function block_editor(): void {
		$screen = get_current_screen();
		$post   = get_post();
		if ( null === $screen || 'post' !== $screen->base || ! self::allows( $post ) ) {
			return;
		}
		$this->load( $post );
		wp_enqueue_script( 'genready-editor-panel', plugins_url( 'assets/editor-panel.js', GENREADY_FILE ), array( self::HANDLE, 'wp-plugins', 'wp-element', 'wp-data', 'wp-editor', 'wp-edit-post' ), Page::asset_version( 'assets/editor-panel.js' ), true );
	}

	/**
	 * Load the script of the box in the classic editor.
	 *
	 * @param string $hook Hook suffix of the current admin page.
	 */
	public function classic_editor( $hook ): void {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}
		$screen = get_current_screen();
		$post   = get_post();
		if ( null !== $screen && ! $screen->is_block_editor() && self::allows( $post ) ) {
			$this->load( $post );
		}
	}

	/**
	 * Add the box of the classic editor. The block editor hides it because of its flag.
	 *
	 * @param string $post_type Post type of the screen.
	 * @param mixed  $post      The open post. Other screens give a comment or a link.
	 */
	public function add_box( $post_type, $post ): void {
		if ( ! self::allows( $post ) ) {
			return;
		}
		add_meta_box(
			self::HANDLE,
			'GenReady',
			static function (): void {
				echo '<div id="genready-editor-box"></div>';
			},
			$post_type,
			'side',
			'default',
			array( '__back_compat_meta_box' => true )
		);
	}

	/**
	 * Whether posts of a type have public pages to scan. An attachment is a file.
	 *
	 * @param string $post_type Post type.
	 */
	public static function shows_for( string $post_type ): bool {
		return 'attachment' !== $post_type && is_post_type_viewable( $post_type );
	}

	/**
	 * Whether this person gets the panel for a post.
	 *
	 * @param mixed $post The open post, or something else.
	 */
	private static function allows( $post ): bool {
		return $post instanceof \WP_Post && self::shows_for( $post->post_type ) && Rest::permission() && current_user_can( 'edit_post', $post->ID );
	}

	/**
	 * Load the script and the style that both editors use, with the first data.
	 *
	 * @param \WP_Post $post The open post.
	 */
	private function load( \WP_Post $post ): void {
		wp_enqueue_style( self::HANDLE, plugins_url( 'assets/editor.css', GENREADY_FILE ), array(), Page::asset_version( 'assets/editor.css' ) );
		wp_enqueue_script( self::HANDLE, plugins_url( 'assets/editor.js', GENREADY_FILE ), array( 'wp-api-fetch', 'wp-i18n' ), Page::asset_version( 'assets/editor.js' ), true );
		wp_set_script_translations( self::HANDLE, 'genready' );
		wp_add_inline_script( self::HANDLE, 'window.genreadyEditor = ' . wp_json_encode( $this->data( $post ), JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
	}

	/**
	 * The first data of the script.
	 *
	 * @param \WP_Post $post The open post.
	 */
	private function data( \WP_Post $post ): array {
		$current = $this->rest->current( $post->ID );
		$last    = $current['last'];
		$waiting = $current['waiting'];
		return array(
			'ns'        => Rest::NS,
			'post'      => $post->ID,
			'connected' => null !== $this->store->load(),
			'account'   => admin_url( 'options-general.php?page=' . Page::SLUG . '#genready-account' ),
			'open'      => EditorRest::is_open( $post ),
			'statuses'  => array_values( get_post_stati( array( 'public' => true ) ) ),
			// 0 for a new post: its time is 0000-00-00.
			'modified'  => max( 0, (int) strtotime( $post->post_modified_gmt . ' UTC' ) ),
			'last'      => null === $last ? null : EditorRest::summary( $last, $this->rest->before( $post->ID, $last['id'] ) ) + array( 'scan' => $last['id'] ),
			'waiting'   => null === $waiting ? null : array(
				'scan' => $waiting['id'],
				'when' => EditorRest::date( $waiting['at'] ),
			),
		);
	}
}
