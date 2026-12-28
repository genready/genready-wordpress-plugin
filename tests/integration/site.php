<?php
/**
 * Steps on the test site that need WordPress: login, and one rule of one plugin, as the settings page of that plugin
 * turns it on. It runs as a web request of the administrator, so each plugin sees the real server and its own admin
 * code. run.sh copies it into a site that listens on 127.0.0.1 and exists only in the job.
 */
define( 'WP_ADMIN', true );
$GLOBALS['wp_filter'] = array(
	'determine_current_user' => array( 99 => array( array( 'function' => static fn() => 1, 'accepted_args' => 1 ) ) ),
);
ob_start();
require __DIR__ . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';

$out = array( 'step' => $_GET['step'] ?? '', 'ok' => true );
try {
	$note = test_step( $out['step'], (string) ( $_GET['value'] ?? '' ) );
	if ( null !== $note ) {
		$out['note'] = $note;
	}
} catch ( Throwable $e ) {
	$out['ok']    = false;
	$out['error'] = get_class( $e ) . ': ' . $e->getMessage() . ' in ' . basename( $e->getFile() ) . ':' . $e->getLine();
}
$printed = trim( wp_strip_all_tags( ob_get_clean() ) );
if ( '' !== $printed ) {
	$out['printed'] = substr( $printed, 0, 500 );
}
echo json_encode( $out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR );

function must( $value, $what ) {
	if ( is_wp_error( $value ) ) {
		throw new RuntimeException( $what . ': ' . $value->get_error_message() );
	}
	if ( ! $value ) {
		throw new RuntimeException( $what . ' gave ' . var_export( $value, true ) );
	}
	return $value;
}

/** Lists of the biggest size that the plugin accepts (as in tests/Unit/Bots/StartTest.php). */
function biggest_lists( string $date ): array {
	$data  = array(
		'format'     => 1,
		'date'       => $date,
		'lists'      => array_fill_keys( array_unique( array_filter( array_column( GenReady\Bots\Catalog::BOTS, 'list' ) ) ), array( '66.249.64.0/19' ) ),
		'cloudflare' => array( '104.16.0.0/13' ),
	);
	$bytes = strlen( json_encode( $data ) );
	for ( $i = 1000; $bytes < GenReady\Bots\Lists::MAX_BYTES - 20; $i++ ) {
		$prefix                       = sprintf( '%d.%d.%d.%d', 1 + intdiv( $i, 100000 ), intdiv( $i, 1000 ) % 100, intdiv( $i, 10 ) % 100, $i % 10 );
		$data['lists']['anthropic'][] = $prefix;
		$bytes                       += strlen( $prefix ) + 3;
	}
	return $data;
}

function test_step( $step, $value ) {
	switch ( $step ) {
		case 'permalinks':
			update_option( 'permalink_structure', '/%postname%/' );
			$GLOBALS['wp_rewrite']->init();
			flush_rewrite_rules( true );
			must( strpos( (string) file_get_contents( ABSPATH . '.htaccess' ), 'RewriteRule . /index.php' ), 'the WordPress block in .htaccess' );
			return null;

		// What the server really uses. A setting that did not arrive must stop the site, or its checks test something else.
		case 'state':
			must( ! extension_loaded( 'xdebug' ), 'a server without Xdebug' );
			must( opcache_get_status( false )['opcache_enabled'] ?? false, 'the opcode cache' );
			must( '0' === ini_get( 'opcache.revalidate_freq' ), 'the settings of the test' );
			must( 'fpm' !== $value || 'fpm-fcgi' === PHP_SAPI, 'PHP-FPM' );
			return array(
				'php'               => PHP_VERSION,
				'sapi'              => PHP_SAPI,
				'disable_functions' => ini_get( 'disable_functions' ),
				'memory_limit'      => ini_get( 'memory_limit' ),
				'auto_prepend_file' => str_replace( ABSPATH, '', ini_get( 'auto_prepend_file' ) ),
				'mu-plugins'        => str_replace( ABSPATH, '', WPMU_PLUGIN_DIR ),
			);
		case 'login':
			wp_set_auth_cookie( 1, true );
			return null;
		// The name of a plugin as WordPress knows it, and its version. The tab must show this name.
		case 'plugin':
			$plugin = must( get_plugins( '/' . $value ), "the plugin $value" );
			return reset( $plugin )['Name'] . ' version ' . reset( $plugin )['Version'];
		// A line in the PHP log, and a warning for caught.php, to prove that both work.
		case 'log':
			error_log( $value );
			GenReady\Bots\set_error_handler( static fn() => true );
			trigger_error( $value );
			restore_error_handler();
			return null;

		// "How to fix" for the first rule in .htaccess that can refuse this bot. The texts are those of the plugin.
		case 'rule-steps':
			$rules = new GenReady\Bots\ServerRules();
			foreach ( $rules->find( $rules->read( ABSPATH . '.htaccess' ) ) as $rule ) {
				if ( in_array( $value, $rule['bots'], true ) ) {
					return GenReady\Bots\FixSteps::rule_steps( $rule + array( 'file' => '.htaccess' ) );
				}
			}
			throw new RuntimeException( "no rule refuses $value" );

		// The biggest lists in the plugin and in the option, and a page that leaves so many MB for the check.
		case 'biggest-lists':
			$file = WP_PLUGIN_DIR . '/genready/data/bot-lists.json';
			$text = json_encode( biggest_lists( gmdate( 'Y-m-d' ) ) );
			must( strlen( $text ) === file_put_contents( $file, $text ), 'bot-lists.json' );
			must( update_option( 'genready_bot_lists', biggest_lists( gmdate( 'Y-m-d', time() + DAY_IN_SECONDS ) ), false ), 'genready_bot_lists' );
			$code = '<?php add_action( "shutdown", static function () {
				$limit = wp_convert_hr_to_bytes( ini_get( "memory_limit" ) );
				while ( $limit - memory_get_usage() > ' . (int) $value . ' * 1048576 ) {
					$GLOBALS["test_fill"][] = str_repeat( "x", $limit - memory_get_usage() - ' . (int) $value . ' * 1048576 > 4194304 ? 2090000 : 4000 );
				}
				file_put_contents( "/var/test/free.txt", round( ( $limit - memory_get_usage() ) / 1048576, 1 ) . "\n", FILE_APPEND );
				// The recorder has its shutdown function already. This one runs after it and sees the peak.
				$before = memory_get_usage();
				register_shutdown_function( static function () use ( $before ) {
					file_put_contents( "/var/test/took.txt", round( ( memory_get_peak_usage() - $before ) / 1048576, 1 ) . "\n", FILE_APPEND );
				} );
			}, PHP_INT_MAX );';
			must( wp_convert_hr_to_bytes( ini_get( 'memory_limit' ) ) > 0, 'a server with a memory limit' );
			must( file_put_contents( WPMU_PLUGIN_DIR . '/test-fill.php', $code ), 'test-fill.php' );
			return strlen( $text ) . ' bytes';

		/*
		 * All In One Security. Both rules get their values as its settings page writes them. run.sh turns gethostbyaddr()
		 * off, as some hosts do. The rule then trusts only its list of ranges, and here the list has no range of our
		 * Googlebot. So it refuses the real Googlebot, always, without a lookup in the network. With the value "published"
		 * the list has all ranges of Google, as after the download that the plugin makes itself.
		 */
		case 'aios-fake-googlebots':
			$config = $GLOBALS['aiowps_firewall_config'];
			must( in_array( 'gethostbyaddr', array_map( 'trim', explode( ',', ini_get( 'disable_functions' ) ) ), true ), 'a server without gethostbyaddr()' );
			$published = json_decode( (string) file_get_contents( WP_PLUGIN_DIR . '/genready/data/bot-lists.json' ), true );
			$config->set_value( 'aiowps_googlebot_ip_ranges', 'published' === $value ? must( $published['lists']['googlebot'], 'the ranges of Googlebot' ) : array( '66.249.64.0/19' ) );
			$config->set_value( 'aiowps_block_fake_googlebots', 'off' !== $value );
			return null;
		// What PHP sees behind Cloudflare, and the setting of the plugin for it on a new site.
		case 'cloudflare':
			$published = json_decode( (string) file_get_contents( WP_PLUGIN_DIR . '/genready/data/bot-lists.json' ), true );
			must( GenReady\Bots\IpRanges::contains( $published['cloudflare'], $_SERVER['REMOTE_ADDR'] ), 'an address of Cloudflare in REMOTE_ADDR' );
			must( '' !== $value && $value === ( $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '' ), 'the address of the visitor in CF-Connecting-IP' );
			must( empty( $GLOBALS['aiowps_firewall_config']->get_value( 'aios_ip_retrieve_method' ) ), 'the default address setting' );
			must( $_SERVER['REMOTE_ADDR'] === AIOS_Helper::get_user_ip_address(), 'the address of Cloudflare in the plugin' );
			return null;
		// The button "Save settings" of its page for the address calls this function.
		case 'aios-address':
			$id = must( array_search( $value, AIOS_Abstracted_Ids::get_ip_retrieve_methods(), true ), "the choice $value" );
			if ( ! class_exists( 'AIOWPSecurity_Commands' ) ) {
				require_once AIO_WP_SECURITY_PATH . '/classes/wp-security-commands.php';
			}
			$answer = ( new AIOWPSecurity_Commands() )->perform_save_ip_settings( array( 'aiowps_ip_retrieve_method' => (string) $id ) );
			must( 'success' === $answer['status'], 'perform_save_ip_settings' );
			must( (string) $id === (string) $GLOBALS['aiowps_firewall_config']->get_value( 'aios_ip_retrieve_method' ), 'the setting of the firewall' );
			return $value;
		case 'aios-request-strings':
			$GLOBALS['aiowps_firewall_config']->set_value( 'aiowps_6g_block_request', true );
			return null;
		case 'aios-user-agents':
			$config = $GLOBALS['aiowps_firewall_config'];
			$config->set_value( 'aiowps_blacklist_user_agents', array( $value ) );
			$config->set_value( 'aiowps_enable_blacklisting', '1' );
			return null;
		// Its login page has a secret address now. The own function of the plugin gives the values to its firewall.
		case 'aios-login':
			global $aio_wp_security;
			$aio_wp_security->configs->set_value( 'aiowps_enable_brute_force_attack_prevention', 'off' === $value ? '' : '1', true );
			$aio_wp_security->configs->set_value( 'aiowps_brute_force_secret_word', 'secret', true );
			$aio_wp_security->configs->set_value( 'aiowps_cookie_based_brute_force_redirect_url', 'http://127.0.0.1', true );
			AIOWPSecurity_Configure_Settings::set_cookie_based_bruteforce_firewall_configs();
			return null;
		case 'aios-maintenance':
			global $aio_wp_security;
			$aio_wp_security->configs->set_value( 'aiowps_site_lockout', '1', true );
			return null;
		case 'aios-mu':
		case 'aios-wpconfig':
		case 'aios-prepend':
			AIOWPSecurity_Utility_Firewall::get_firewall_rules_path( true );
			must( AIOWPSecurity_Utility_Firewall::get_bootstrap_file()->insert_contents(), 'aios-bootstrap.php' );
			$file = array(
				'aios-mu'       => 'get_muplugin_file',
				'aios-wpconfig' => 'get_wpconfig_file',
				'aios-prepend'  => 'get_server_file',
			)[ $step ];
			$file = AIOWPSecurity_Utility_Firewall::$file();
			must( $file->insert_contents(), $step );
			return get_class( $file );

		// Wordfence. The attack network is off: no invented attack data leaves the job.
		case 'wordfence-quiet':
			wfConfig::set( 'other_WFNet', 0 );
			return null;
		// Its firewall no longer blocks by name. WordPress starts first, and the plugin blocks then.
		case 'wordfence-late':
			wfConfig::set( 'disableWAFIPBlocking', 1 );
			return null;
		case 'wordfence-prepend':
			must( WP_Filesystem(), 'WP_Filesystem' );
			wfWAFAutoPrependHelper::helper( 'apache-mod_php', null )->performInstallation( $GLOBALS['wp_filesystem'] );
			return null;
		case 'wordfence-block':
			wfBlock::create( array( 'type' => 'custom-pattern', 'duration' => 0, 'reason' => 'test', 'userAgent' => '*Googlebot*' ) );
			must( wfBlock::patternBlocks( true ), 'pattern block' );
			wfWAFIPBlocksController::synchronizeConfigSettings();
			return null;
		// The end of learning mode, as in wordfenceClass.php (there after 7 days).
		case 'wordfence-enable':
			$storage = wfWAF::getInstance()->getStorageEngine();
			$old     = $storage->getConfig( 'wafStatus' );
			$storage->setConfig( 'wafStatus', 'enabled' );
			$storage->setConfig( 'learningModeGracePeriodEnabled', 0 );
			$storage->unsetConfig( 'learningModeGracePeriod' );
			( new wfFirewall() )->syncStatus( true );
			must( 'learning-mode' === $old && 'enabled' === $storage->getConfig( 'wafStatus' ), "the change from $old to enabled" );
			return null;

		// Kadence Security. Lockouts and user agent rules run only when the IP detection is set. A step of its own:
		// the plugin decides at its start which modules run.
		case 'kadence-start':
			ITSEC_Modules::set_setting( 'global', 'proxy', 'disabled' );
			ITSEC_Modules::set_setting( 'global', 'onboard_complete', true ); // Its menu "Firewall" needs this.
			ITSEC_Storage::save();
			must( ITSEC_Lib_IP_Detector::is_configured(), 'IP detection' );
			return null;
		case 'kadence-htaccess':
			ITSEC_Modules::set_setting( 'global', 'write_files', true );
			ITSEC_Modules::set_setting( 'ban-users', 'enable_ban_lists', true );
			ITSEC_Modules::set_setting( 'ban-users', 'agent_list', explode( ',', $value ) );
			ITSEC_Storage::save();
			must( ITSEC_Files::regenerate_server_config( false ), 'regenerate_server_config' );
			return null;

		// Really Simple Security: all free switches that write a file.
		case 'rsssl':
			foreach ( array( 'disable_indexing', 'block_code_execution_uploads', 'x_content_type_options', 'enable_firewall' ) as $option ) {
				rsssl_update_option( $option, 1 );
			}
			rsssl_request_managed_rule_rebuild();
			return null;

		// Jetpack: the data by hand. An owner needs an account for it.
		case 'jetpack-block':
			update_option( 'jetpack_waf_ip_block_list', $value );
			update_option( 'jetpack_waf_ip_block_list_enabled', true );
			Jetpack_Options::update_option( 'active_modules', array( 'waf' ) );
			$result = Automattic\Jetpack\Waf\Waf_Initializer::on_waf_activation();
			return is_wp_error( $result ) ? $result->get_error_message() : $result; // "Site is not registered" is normal here.
		case 'jetpack-prepend':
			update_option( 'jetpack_waf_share_data', false );
			$file = ( new Automattic\Jetpack\Waf\Waf_Standalone_Bootstrap() )->generate();
			// The manual of Jetpack asks the owner to add this line. The file of WordPress ends without a new line.
			must( file_put_contents( ABSPATH . '.htaccess', "\nphp_value auto_prepend_file '$file'\n", FILE_APPEND ), '.htaccess' );
			return null;
	}
	throw new RuntimeException( 'unknown step' );
}
