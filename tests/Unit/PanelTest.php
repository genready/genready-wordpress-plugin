<?php
namespace GenReady\Tests\Unit;

use Brain\Monkey;
use GenReady\Admin\Reports;
use GenReady\Editor\EditorRest;
use GenReady\Editor\PageScans;
use GenReady\Editor\Panel;

require_once __DIR__ . '/RestTestCase.php';

class PanelTest extends RestTestCase {
	const OTHER_ID = '66666666-7777-4888-9999-000000000000';
	const TOKEN    = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQ';
	const PAGE     = 'https://example.com/pricing/';

	/** @var array<string, array> Dependencies by script handle. */
	private $scripts = array();
	/** @var array */
	private $styles = array();
	/** @var string */
	private $inline = '';
	/** @var array[] */
	private $boxes = array();
	/** @var object|null */
	private $screen;
	/** @var string[] */
	private $may = array( 'manage_options', 'edit_post' );

	protected function setUp(): void {
		parent::setUp();
		$this->scripts = array();
		$this->styles  = array();
		$this->inline  = '';
		$this->boxes   = array();
		$this->may     = array( 'manage_options', 'edit_post' );
		$this->screen( 'post', true );
		$this->options['date_format'] = 'j F Y';
		Monkey\Functions\when( 'current_user_can' )->alias( function ( $capability ) { return in_array( $capability, $this->may, true ); } );
		Monkey\Functions\when( 'get_current_screen' )->alias( function () { return $this->screen; } );
		Monkey\Functions\when( 'is_post_type_viewable' )->alias( function ( $type ) { return in_array( $type, array( 'page', 'post', 'attachment' ), true ); } );
		Monkey\Functions\when( 'get_post_stati' )->justReturn( array( 'publish' => 'publish' ) );
		Monkey\Functions\when( 'plugins_url' )->alias( function ( $p ) { return 'https://example.com/wp-content/plugins/genready/' . $p; } );
		Monkey\Functions\when( 'wp_enqueue_script' )->alias( function ( $handle, $src = '', $deps = array() ) { $this->scripts[ $handle ] = $deps; } );
		Monkey\Functions\when( 'wp_enqueue_style' )->alias( function ( $handle ) { $this->styles[] = $handle; } );
		Monkey\Functions\when( 'wp_set_script_translations' )->justReturn( true );
		Monkey\Functions\when( 'wp_add_inline_script' )->alias( function ( $handle, $js, $where ) { $this->inline = "$handle $where $js"; } );
		Monkey\Functions\when( 'add_meta_box' )->alias( function ( ...$args ) { $this->boxes[] = $args; } );
		$this->open( 5 );
	}

	/** The post that the editor has open. */
	private function open( int $id ): void {
		$posts = &$this->posts;
		$facts = &$this->post_facts;
		Monkey\Functions\when( 'get_post' )->alias( function () use ( $id, &$facts ) { return new \WP_Post( $id, ...( $facts[ $id ] ?? array() ) ); } );
	}

	private function screen( string $base, bool $block ): void {
		$this->screen = new class( $base, $block ) {
			/** @var string */
			public $base;
			/** @var bool */
			private $block;
			public function __construct( string $base, bool $block ) {
				$this->base  = $base;
				$this->block = $block;
			}
			public function is_block_editor(): bool {
				return $this->block;
			}
		};
	}

	private function panel(): Panel {
		$scans = $this->scans();
		return new Panel( $this->store, new EditorRest( $this->store, $this->rest(), new Reports( $this->store, $this->client, $scans ), $scans, new PageScans() ) );
	}

	/** window.genreadyEditor as the script gets it. */
	private function data(): array {
		$this->assertStringStartsWith( 'genready-editor before window.genreadyEditor = ', $this->inline );
		return json_decode( rtrim( substr( $this->inline, strlen( 'genready-editor before window.genreadyEditor = ' ) ), ';' ), true );
	}

	public function test_the_block_editor_of_a_page_loads_both_scripts(): void {
		$this->panel()->block_editor();
		$this->assertSame( array( 'genready-editor', 'genready-editor-panel' ), array_keys( $this->scripts ) );
		$this->assertSame( array( 'wp-api-fetch', 'wp-i18n' ), $this->scripts['genready-editor'] );
		$this->assertSame( array( 'genready-editor', 'wp-plugins', 'wp-element', 'wp-data', 'wp-editor', 'wp-edit-post' ), $this->scripts['genready-editor-panel'] );
		$this->assertSame( array( 'genready-editor' ), $this->styles );
		$this->panel()->classic_editor( 'post.php' );
		$this->assertCount( 2, $this->scripts, 'admin_enqueue_scripts runs in the block editor too' );
	}

	public function test_the_site_editor_and_the_widgets_get_nothing(): void {
		foreach ( array( 'site-editor', 'widgets', 'appearance_page_gutenberg-edit-site' ) as $base ) {
			$this->screen( $base, true );
			$this->panel()->block_editor();
		}
		$this->screen = null;
		$this->panel()->block_editor();
		$this->assertSame( array(), $this->scripts );
	}

	public function test_the_classic_editor_loads_one_script_and_a_box(): void {
		$this->screen( 'post', false );
		foreach ( array( 'index.php', 'edit.php', 'options-general.php' ) as $hook ) {
			$this->panel()->classic_editor( $hook );
		}
		$this->assertSame( array(), $this->scripts );
		$this->panel()->classic_editor( 'post.php' );
		$this->assertSame( array( 'genready-editor' ), array_keys( $this->scripts ) );
		$this->panel()->add_box( 'page', get_post( 5 ) );
		list( $id, $title, $callback, $type, $context, , $args ) = $this->boxes[0];
		$this->assertSame( array( 'genready-editor', 'GenReady', 'page', 'side' ), array( $id, $title, $type, $context ) );
		$this->assertSame( array( '__back_compat_meta_box' => true ), $args, 'the block editor hides this box' );
		$this->expectOutputString( '<div id="genready-editor-box"></div>' );
		$callback();
	}

	public function test_a_type_without_public_pages_and_an_attachment_get_nothing(): void {
		foreach ( array( 'wp_block', 'attachment' ) as $type ) {
			$this->post_facts[5] = array( 'publish', '', $type );
			$this->panel()->block_editor();
			$this->panel()->add_box( $type, get_post( 5 ) );
		}
		$this->assertSame( array( array(), array() ), array( $this->scripts, $this->boxes ) );
	}

	public function test_an_author_gets_nothing(): void {
		foreach ( array( array( 'edit_post' ), array( 'manage_options' ) ) as $may ) {
			$this->may = $may;
			$this->panel()->block_editor();
			$this->panel()->add_box( 'page', get_post( 5 ) );
		}
		$this->assertSame( array( array(), array() ), array( $this->scripts, $this->boxes ) );
	}

	public function test_the_first_data_shows_the_last_scan_without_a_call(): void {
		( new PageScans() )->remember( self::PAGE, self::REPORT_ID, array( 'score' => 72, 'problems' => 4 ), 1798452000, '' );
		$this->scans()->remember( self::OTHER_ID, self::PAGE, self::TOKEN );
		$this->panel()->block_editor();
		$data = $this->data();
		$this->assertSame(
			array( 'ns', 'post', 'connected', 'account', 'open', 'statuses', 'modified', 'last', 'waiting' ),
			array_keys( $data )
		);
		$this->assertSame( array( 'genready/v1', 5, false, true, array( 'publish' ), strtotime( '2027-01-01 10:00:00 UTC' ) ), array( $data['ns'], $data['post'], $data['connected'], $data['open'], $data['statuses'], $data['modified'] ) );
		$this->assertSame( 'https://example.com/wp-admin/options-general.php?page=genready#genready-account', $data['account'] );
		$this->assertSame( array( 72, 'Fair', 4, self::REPORT_ID ), array( $data['last']['score'], $data['last']['band'], $data['last']['problems'], $data['last']['scan'] ) );
		$this->assertSame( gmdate( 'j F Y', 1798452000 ), $data['last']['when'] );
		$this->assertSame( array( self::OTHER_ID, gmdate( 'j F Y' ) ), array( $data['waiting']['scan'], $data['waiting']['when'] ) );
		$this->assertSame( array(), array_merge( $this->client->requests, $this->client->publics ) );
	}

	public function test_the_first_data_says_what_changed_without_a_call(): void {
		$pages = new PageScans();
		$pages->remember( self::PAGE, self::REPORT_ID, array( 'score' => 72, 'problems' => 1, 'checks' => array( 'h' => 'fail' ), 'names' => array( 'h' => 'Heading Structure' ) ), 1798452000, '' );
		$pages->remember( self::PAGE, self::OTHER_ID, array( 'score' => 85, 'problems' => 0, 'checks' => array( 'h' => 'pass' ), 'names' => array( 'h' => 'Heading Structure' ) ), 1798452060, '' );
		$this->open( 5 );
		$this->screen( 'post', true );
		$this->panel()->block_editor();
		$progress = $this->data()['last']['progress'];
		$this->assertSame( '13 points higher than in the scan before (72)', $progress['text'] );
		$this->assertSame( array( array( 'label' => '1 problem solved', 'names' => array( 'Heading Structure' ) ) ), $progress['lists'] );
		$this->assertSame( array(), array_merge( $this->client->requests, $this->client->publics ) );
	}

	public function test_the_first_data_cannot_end_the_script(): void {
		Monkey\Functions\when( 'wp_date' )->justReturn( '</script><script>alert(1)</script>' );
		( new PageScans() )->remember( self::PAGE, self::REPORT_ID, array( 'score' => 72, 'problems' => 4 ), 1000, '' );
		$this->panel()->block_editor();
		$this->assertStringNotContainsString( '<', $this->inline );
		$this->assertSame( '</script><script>alert(1)</script>', $this->data()['last']['when'] );
	}

	public function test_a_new_post_has_no_scan(): void {
		$this->open( 9 );
		$this->post_facts[9] = array( 'auto-draft' );
		$this->connect();
		$this->panel()->block_editor();
		$data = $this->data();
		$this->assertSame( array( true, false, null, null ), array( $data['connected'], $data['open'], $data['last'], $data['waiting'] ) );
	}

	public function test_a_password_closes_the_page(): void {
		$this->post_facts[5] = array( 'publish', 'secret' );
		$this->panel()->block_editor();
		$this->assertFalse( $this->data()['open'] );
	}

	public function test_it_hooks_both_editors(): void {
		Monkey\Actions\expectAdded( 'enqueue_block_editor_assets' )->once();
		Monkey\Actions\expectAdded( 'admin_enqueue_scripts' )->once();
		Monkey\Actions\expectAdded( 'add_meta_boxes' )->once()->with( \Mockery::type( 'array' ), 10, 2 );
		$this->panel()->register();
		$this->addToAssertionCount( 1 );
	}
}
