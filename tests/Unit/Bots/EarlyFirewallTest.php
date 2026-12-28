<?php
namespace GenReady\Tests\Unit\Bots;

use GenReady\Bots\EarlyFirewall;
use PHPUnit\Framework\TestCase;

class EarlyFirewallTest extends TestCase {
	const ROOT    = '/var/www/site/';
	const PLUGINS = '/var/www/site/wp-content/plugins';

	/** @var string[] Temporary folders to remove. */
	private $folders = array();

	protected function tearDown(): void {
		foreach ( $this->folders as $folder ) {
			self::remove_tree( $folder );
		}
		parent::tearDown();
	}

	private static function remove_tree( string $path ): void {
		if ( is_link( $path ) || is_file( $path ) ) {
			unlink( $path );
			return;
		}
		if ( is_dir( $path ) ) {
			foreach ( array_diff( scandir( $path ), array( '.', '..' ) ) as $name ) {
				self::remove_tree( $path . '/' . $name );
			}
			rmdir( $path );
		}
	}

	/** The files of a request: the WordPress start, the given early files, then wp-settings.php and what follows. */
	private function request( array $early, array $late = array() ): array {
		return array_merge(
			array( '/var/www/site/index.php', '/var/www/site/wp-blog-header.php', '/var/www/site/wp-load.php' ),
			$early,
			array( '/var/www/site/wp-config.php', '/var/www/site/wp-settings.php' ),
			$late
		);
	}

	private function find( array $included, string $root = self::ROOT, string $plugins = self::PLUGINS ): ?array {
		return ( new EarlyFirewall() )->find( $included, $root, $plugins );
	}

	/** The slugs in the order of the result. */
	private function slugs( array $found ): array {
		return array_column( $found, 'slug' );
	}

	public function known_files(): array {
		return array(
			'wordfence'    => array( '/var/www/site/wordfence-waf.php', 'wordfence' ),
			'aios'         => array( '/var/www/site/aios-bootstrap.php', 'all-in-one-wp-security-and-firewall' ),
			'ninja'        => array( '/var/www/site/wp-content/nfwlog/ninjafirewall.php', 'ninjafirewall' ),
			'patchstack'   => array( '/var/www/site/wp-content/plugins/patchstack/includes/mu-plugin-ap.php', 'patchstack' ),
			'secnin'       => array( '/var/www/site/secnin-waf.php', 'security-ninja' ),
			'malcare'      => array( '/var/www/site/malcare-waf.php', 'malcare-security' ),
			'rsssl'        => array( '/var/www/site/wp-content/firewall.php', 'really-simple-ssl' ),
			'jetpack file' => array( '/var/www/site/wp-content/jetpack-waf/bootstrap.php', 'jetpack' ),
		);
	}

	/**
	 * @dataProvider known_files
	 */
	public function test_known_files( string $file, string $slug ): void {
		$found = $this->find( $this->request( array( $file ) ) );
		$this->assertCount( 1, $found );
		$this->assertSame( $slug, $found[0]['slug'] );
		$this->assertSame( basename( $file ), $found[0]['file'] );
	}

	public function test_files_of_a_plugin_folder_before_wp_settings_name_the_plugin_once(): void {
		$found = $this->find(
			$this->request(
				array(
					'/var/www/site/wordfence-waf.php',
					'/var/www/site/wp-content/plugins/wordfence/waf/bootstrap.php',
					'/var/www/site/wp-content/plugins/wordfence/vendor/wordfence/wf-waf/src/lib/health.php',
					'/var/www/site/wp-content/plugins/wordfence/lib/wfVersionSupport.php',
				)
			)
		);
		$this->assertSame( array( 'wordfence' ), $this->slugs( $found ) );
		$this->assertSame( 'wordfence-waf.php', $found[0]['file'], 'The first file is the one that is shown.' );
	}

	/** The early firewall of Wordfence includes its compiled rules from its own folder in wp-content. */
	public function test_the_files_of_wordfence_in_wflogs_belong_to_wordfence(): void {
		$early = array(
			'/var/www/site/wordfence-waf.php',
			'/var/www/site/wp-content/plugins/wordfence/waf/bootstrap.php',
			'/var/www/site/wp-content/wflogs/rules.php',
			'/var/www/site/wp-content/wflogs/config-synced.php',
		);
		$this->assertSame( array( array( 'slug' => 'wordfence', 'file' => 'wordfence-waf.php' ) ), $this->find( $this->request( $early ) ) );
		$this->assertSame( array( 'wordfence' ), $this->slugs( $this->find( $this->request( array( '/var/www/site/wp-content/wflogs/rules.php' ) ) ) ) );
	}

	/** Both files are read as text today, never included. They stay with their plugin if this changes. */
	public function test_the_settings_of_all_in_one_security_belong_to_it(): void {
		$early = array(
			'/var/www/site/aios-bootstrap.php',
			'/var/www/site/wp-content/uploads/aios/firewall-rules/settings.php',
			'/var/www/site/wp-content/uploads/aios/firewall-rules/allowlist.php',
		);
		$this->assertSame( array( 'all-in-one-wp-security-and-firewall' ), $this->slugs( $this->find( $this->request( $early ) ) ) );
	}

	public function test_files_with_the_same_names_in_other_folders_are_still_reported(): void {
		$early = array(
			'/var/www/site/wordfence-waf.php',
			'/var/www/site/wp-content/rules.php',
			'/var/www/site/wp-content/uploads/rules.php',
			'/opt/tool/rules.php',
			'/opt/wflogs-old/rules.php',
			'/opt/firewall-rules/settings.php',
			'/var/www/site/wflogs.php',
		);
		$found = $this->find( $this->request( $early ) );
		$this->assertSame( array( 'wordfence-waf.php', 'wp-content/rules.php', 'uploads/rules.php', 'tool/rules.php', 'wflogs-old/rules.php', 'firewall-rules/settings.php', 'wflogs.php' ), array_column( $found, 'file' ) );
		$this->assertSame( array( 'wordfence', '', '', '', '', '', '' ), $this->slugs( $found ) );
	}

	public function test_a_known_plugin_folder_without_its_loader_file_still_names_the_plugin(): void {
		$found = $this->find( $this->request( array( '/var/www/site/wp-content/plugins/ninjafirewall/lib/x.php' ) ) );
		$this->assertSame( array( 'ninjafirewall' ), $this->slugs( $found ) );
		$this->assertSame( 'x.php', $found[0]['file'] );
	}

	public function test_wordpress_files_and_wp_config_are_ignored(): void {
		$included = array(
			'/var/www/site/index.php',
			'/var/www/site/wp-blog-header.php',
			'/var/www/site/wp-load.php',
			'/var/www/site/wp-login.php',
			'/var/www/site/wp-admin/admin.php',
			'/var/www/site/wp-admin/includes/misc.php',
			'/var/www/site/wp-includes/load.php',
			'/var/www/site/wp-config.php',
			'/var/www/wp-config.php',
			'/var/www/site/wp-settings.php',
		);
		$this->assertSame( array(), $this->find( $included ) );
	}

	public function test_wp_config_further_up_is_no_wordpress_file(): void {
		$found = $this->find( array( '/var/wp-config.php', '/var/www/site/wp-settings.php' ) );
		$this->assertSame( array( 'wp-config.php' ), array_column( $found, 'file' ) );
	}

	public function test_advanced_headers_of_really_simple_security_is_ignored(): void {
		$this->assertSame( array(), $this->find( $this->request( array( '/var/www/site/wp-content/advanced-headers.php' ) ) ) );
	}

	public function test_an_unknown_file_gives_its_last_folder_and_never_the_path(): void {
		$found = $this->find( $this->request( array( '/opt/security/prepend.php' ) ) );
		$this->assertSame( array( array( 'slug' => '', 'file' => 'security/prepend.php' ) ), $found );
	}

	/** Path of the file, the WordPress folder, and what the tab may show. */
	public function shown_names(): array {
		$site = '/home/anna/htdocs/example.org/';
		return array(
			'hidden folder in the home'     => array( '/home/anna/.tools/guard.php', $site, '.tools/guard.php' ),
			'home folder'                   => array( '/home/anna/guard.php', $site, 'guard.php' ),
			'wordpress folder'              => array( '/home/anna/htdocs/example.org/guard.php', $site, 'guard.php' ),
			'folder above wordpress'        => array( '/home/anna/htdocs/guard.php', $site, 'guard.php' ),
			'name of the user further down' => array( '/etc/php/anna/guard.php', $site, 'guard.php' ),
			'home of another user'          => array( '/home/bert/guard.php', $site, 'guard.php' ),
			'second disk with homes'        => array( '/home2/bert/guard.php', $site, 'guard.php' ),
			'home on a mac'                 => array( '/Users/bert/guard.php', $site, 'guard.php' ),
			'home of root'                  => array( '/root/guard.php', $site, 'guard.php' ),
			'home in windows'               => array( 'C:\\Users\\Bert\\guard.php', $site, 'guard.php' ),
			'windows, name as it is'        => array( 'D:\\Tools\\Guard.php', $site, 'Tools/Guard.php' ),
			'user of windows, other case'   => array( 'D:\\ANNA\\guard.php', 'C:\\Sites\\Anna\\wp\\', 'guard.php' ),
			'top folder'                    => array( '/guard.php', $site, 'guard.php' ),
			'top folder of a drive'         => array( 'D:\\guard.php', $site, 'guard.php' ),
			'no folder'                     => array( 'guard.php', $site, 'guard.php' ),
			'wp-content'                    => array( $site . 'wp-content/guard.php', $site, 'wp-content/guard.php' ),
		);
	}

	/**
	 * The last folder helps the owner and the host. A folder that can be the name of a user is never shown.
	 *
	 * @dataProvider shown_names
	 */
	public function test_the_last_folder_is_shown_unless_it_can_name_a_user( string $file, string $root, string $shown ): void {
		$found = $this->find( array( $file, $root . 'wp-settings.php' ), $root, $root . 'wp-content/plugins' );
		$this->assertSame( array( array( 'slug' => '', 'file' => $shown ) ), $found );
	}

	/** The hosting panel CloudPanel puts this file before each site. It sets headers for its page cache and refuses nobody. */
	public function test_the_varnish_file_of_cloudpanel_is_no_firewall(): void {
		$this->assertSame( array(), $this->find( array_merge( array( '/home/anna/.varnish-cache/controller.php' ), $this->request( array() ) ) ) );
	}

	public function test_only_the_folder_and_the_name_together_are_the_varnish_file(): void {
		$early = array(
			'/opt/tool/controller.php',
			'/home/anna/.varnish-cache/other.php',
			'/home/anna/old.varnish-cache/controller.php',
			'/home/anna/.varnish-cache/lib/controller.php',
			'/var/www/site/wp-content/plugins/.varnish-cache/controller.php',
		);
		foreach ( $early as $file ) {
			$this->assertCount( 1, $this->find( $this->request( array( '/home/anna/.varnish-cache/controller.php', $file ) ) ), $file );
		}
	}

	public function test_files_after_wp_settings_are_ignored(): void {
		$late = array(
			'/var/www/site/wp-content/advanced-cache.php',
			'/var/www/site/wp-content/object-cache.php',
			'/var/www/site/wp-content/db.php',
			'/var/www/site/wp-content/sunrise.php',
			'/var/www/site/wp-content/mu-plugins/aios-firewall-loader.php',
			'/var/www/site/wp-content/plugins/wordfence/wordfence.php',
			'/var/www/site/wp-content/plugins/other/other.php',
		);
		$this->assertSame( array(), $this->find( $this->request( array(), $late ) ) );
	}

	public function test_without_wp_settings_in_the_list_we_cannot_tell(): void {
		$this->assertNull( $this->find( array( '/var/www/site/wordfence-waf.php' ) ) );
	}

	public function test_a_file_of_our_own_plugin_is_no_early_firewall(): void {
		$own = dirname( __DIR__, 3 ) . '/src/Bots/Check.php';
		$this->assertSame( array(), $this->find( $this->request( array( $own ) ) ) );
	}

	public function test_several_unknown_files_of_one_tool_give_one_line(): void {
		$found = $this->find(
			$this->request(
				array(
					'/opt/tool/prepend.php',
					'/opt/tool/lib/a.php',
					'/opt/tool/lib/deep/b.php',
					'/opt/other/start.php',
					'/var/www/site/wp-content/plugins/odd-firewall/boot.php',
					'/var/www/site/wp-content/plugins/odd-firewall/src/x.php',
				)
			)
		);
		$this->assertSame( array( 'tool/prepend.php', 'other/start.php', 'odd-firewall/boot.php' ), array_column( $found, 'file' ) );
		$this->assertSame( array( '', '', '' ), $this->slugs( $found ) );
	}

	public function test_unknown_files_in_a_shared_folder_are_not_one_tool(): void {
		$found = $this->find( $this->request( array( '/var/www/site/one.php', '/var/www/site/two.php', '/var/www/site/wp-content/three.php', '/var/www/site/wp-content/plugins/four.php' ) ) );
		$this->assertSame( array( 'one.php', 'two.php', 'wp-content/three.php', 'plugins/four.php' ), array_column( $found, 'file' ) );
	}

	public function jetpack_cases(): array {
		$loader = '/var/www/site/wp-content/jetpack-waf/bootstrap.php';
		$plugin = '/var/www/site/wp-content/plugins/jetpack/vendor/composer/autoload_classmap.php';
		$protect = '/var/www/site/wp-content/plugins/jetpack-protect/vendor/autoload.php';
		return array(
			'jetpack'         => array( array( $loader, $plugin ), 'jetpack' ),
			'protect'         => array( array( $loader, $protect ), 'jetpack-protect' ),
			'both'            => array( array( $loader, $plugin, $protect ), 'jetpack' ),
			'none'            => array( array( $loader ), 'jetpack' ),
			'protect no file' => array( array( $protect ), 'jetpack-protect' ),
		);
	}

	/**
	 * @dataProvider jetpack_cases
	 */
	public function test_jetpack_and_jetpack_protect_share_one_file_and_the_loaded_one_gives_the_slug( array $files, string $slug ): void {
		$found = $this->find( $this->request( $files ) );
		$this->assertSame( array( $slug ), $this->slugs( $found ) );
	}

	public function test_a_path_with_a_symbolic_link_in_the_wordpress_folder(): void {
		$real = sys_get_temp_dir() . '/genready-early-' . bin2hex( random_bytes( 6 ) );
		mkdir( $real . '/wp-content/plugins/wordfence', 0777, true );
		$link            = $real . '-link';
		$this->folders[] = $real;
		$this->folders[] = $link;
		symlink( $real, $link );
		$real  = (string) realpath( $real );
		$found = $this->find(
			array(
				$real . '/index.php',
				$real . '/wp-load.php',
				$real . '/wp-config.php',
				$real . '/wordfence-waf.php',
				$real . '/wp-content/plugins/wordfence/waf/bootstrap.php',
				$real . '/wp-settings.php',
			),
			$link . '/',
			$link . '/wp-content/plugins'
		);
		$this->assertSame( array( 'wordfence' ), $this->slugs( $found ) );
	}

	public function test_windows_paths(): void {
		$root  = 'C:\\inetpub\\wwwroot\\site\\';
		$found = $this->find(
			array(
				'C:\\inetpub\\wwwroot\\site\\index.php',
				'C:\\inetpub\\wwwroot\\wp-config.php',
				'c:\\inetpub\\wwwroot\\site\\wordfence-waf.php',
				'C:\\inetpub\\wwwroot\\site\\wp-content\\plugins\\wordfence\\waf\\bootstrap.php',
				'D:\\tools\\prepend.php',
				'C:\\inetpub\\wwwroot\\site\\wp-settings.php',
			),
			$root,
			'C:/inetpub/wwwroot/site/wp-content/plugins'
		);
		$this->assertSame( array( 'wordfence', '' ), $this->slugs( $found ) );
		$this->assertSame( 'tools/prepend.php', $found[1]['file'] );
	}

	public function test_a_value_that_is_no_text_is_skipped(): void {
		$included = $this->request( array( 123, null, '/opt/security/prepend.php' ) );
		$this->assertSame( array( 'security/prepend.php' ), array_column( $this->find( $included ), 'file' ) );
	}

	public function test_wordpress_in_its_own_folder_has_no_unknown_tool(): void {
		$found = $this->find(
			array(
				'/var/www/site/index.php',
				'/var/www/site/wp/wp-blog-header.php',
				'/var/www/site/wp/wp-load.php',
				'/var/www/site/wp-config.php',
				'/var/www/site/wp-blog-header.php',
				'/var/www/site/wp-load.php',
				'/var/www/site/wp/wp-settings.php',
			),
			'/var/www/site/wp/',
			'/var/www/site/wp-content/plugins'
		);
		$this->assertSame( array(), $found );
	}

	public function test_wp_config_with_a_suffix_is_a_wordpress_file_here_and_one_folder_above(): void {
		$found = $this->find( $this->request( array( '/var/www/site/wp-config-local.php', '/var/www/wp-config-local.php', '/var/www/wp-config-staging.php', '/var/www/site/wp-configs.php', '/var/www/site/wp-config.php.bak' ) ) );
		$this->assertSame( array( 'wp-configs.php', 'wp-config.php.bak' ), array_column( $found, 'file' ) );
	}

	/** The files of a Bedrock project, before wp-settings.php. */
	private function bedrock( array $more = array() ): array {
		return array_merge(
			array(
				'/srv/bedrock/web/index.php',
				'/srv/bedrock/web/wp/wp-blog-header.php',
				'/srv/bedrock/web/wp/wp-load.php',
				'/srv/bedrock/web/wp-config.php',
				'/srv/bedrock/vendor/autoload.php',
				'/srv/bedrock/vendor/composer/autoload_real.php',
				'/srv/bedrock/vendor/composer/ClassLoader.php',
				'/srv/bedrock/vendor/vlucas/phpdotenv/src/Dotenv.php',
				'/srv/bedrock/config/application.php',
				'/srv/bedrock/config/environments/development.php',
			),
			$more,
			array( '/srv/bedrock/web/wp/wp-settings.php' )
		);
	}

	private function find_bedrock( array $included ): array {
		return $this->find( $included, '/srv/bedrock/web/wp/', '/srv/bedrock/web/app/plugins' );
	}

	public function test_bedrock_has_no_unknown_tool(): void {
		$this->assertSame( array(), $this->find_bedrock( $this->bedrock() ) );
	}

	public function test_bedrock_with_wordfence_names_wordfence_only(): void {
		$found = $this->find_bedrock(
			$this->bedrock(
				array(
					'/srv/bedrock/web/wp/wordfence-waf.php',
					'/srv/bedrock/web/app/plugins/wordfence/waf/bootstrap.php',
				)
			)
		);
		$this->assertSame( array( array( 'slug' => 'wordfence', 'file' => 'wordfence-waf.php' ) ), $found );
	}

	public function test_a_known_file_or_a_plugin_folder_is_never_hidden_by_the_composer_rule(): void {
		$found = $this->find_bedrock(
			$this->bedrock(
				array(
					'/srv/bedrock/vendor/odd/wordfence-waf.php',
					'/srv/bedrock/config/aios-bootstrap.php',
					'/srv/bedrock/web/app/plugins/odd-firewall/boot.php',
				)
			)
		);
		$this->assertSame( array( 'wordfence', 'all-in-one-wp-security-and-firewall', '' ), $this->slugs( $found ) );
		$this->assertSame( 'odd-firewall/boot.php', $found[2]['file'] );
	}

	public function test_a_vendor_or_config_folder_without_composer_is_no_exception(): void {
		$found = $this->find_bedrock(
			array(
				'/srv/bedrock/web/wp/wp-load.php',
				'/srv/bedrock/config/application.php',
				'/srv/bedrock/vendor/other/file.php',
				'/srv/bedrock/web/wp/wp-settings.php',
			)
		);
		$this->assertSame( array( 'config/application.php', 'other/file.php' ), array_column( $found, 'file' ) );
	}

	public function test_composer_beside_wordpress_or_one_folder_above_is_found_too(): void {
		$beside = $this->find(
			$this->request(
				array(
					'/var/www/site/vendor/autoload.php',
					'/var/www/site/vendor/composer/autoload_real.php',
					'/var/www/site/config/app.php',
				)
			)
		);
		$this->assertSame( array(), $beside );
		$above = $this->find(
			$this->request(
				array(
					'/var/www/vendor/autoload.php',
					'/var/www/vendor/composer/ClassLoader.php',
					'/var/www/config/app.php',
				)
			)
		);
		$this->assertSame( array(), $above );
	}

	public function test_a_file_of_another_folder_next_to_composer_is_not_hidden(): void {
		$found = $this->find( $this->request( array( '/var/www/site/vendor/autoload.php', '/var/www/site/lib/prepend.php', '/var/www/site/vendorish/x.php' ) ) );
		$this->assertSame( array( 'lib/prepend.php', 'vendorish/x.php' ), array_column( $found, 'file' ) );
	}
}
