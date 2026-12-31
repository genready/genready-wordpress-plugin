<?php
/**
 * Hostile and long .htaccess files, as unit and tail: the unit is repeated up to the largest size.
 * Used by ServerRulesTest and by htaccess-memory.php.
 */

return array(
	'many conditions of one rule'                 => array( "RewriteCond %{HTTP_USER_AGENT} bot [NC,OR]\n", "RewriteRule .* - [F]\n", true ),
	'many short user agent conditions'            => array( "RewriteCond %{HTTP_USER_AGENT} a [OR]\n", "RewriteRule .* - [F]\n", true ),
	'many SetEnvIf, no refusal'                   => array( "SetEnvIf User-Agent a b\n", '', false ),
	'many SetEnvIf, one refusal'                  => array( "SetEnvIfNoCase User-Agent bot bad\n", "Deny from env=bad\n", true ),
	'many removals'                               => array( "SetEnvIfNoCase User-Agent bot !bad\n", "SetEnvIfNoCase User-Agent bot bad\nDeny from env=bad\n", false ),
	'many sets and removals'                      => array( "SetEnvIfNoCase User-Agent bot bad\nSetEnvIfNoCase User-Agent spider !bad\n", "Deny from env=bad\n", true ),
	'many Deny lines'                             => array( "Deny from env=a\n", '', false ),
	'many open blocks'                            => array( "<IfModule x>\n", '', false ),
	'many open blocks and rules'                  => array( "<IfModule x>\nRewriteCond %{HTTP_USER_AGENT} ccbot\nRewriteRule .* - [F]\n", '', true ),
	'many markers'                                => array( "# BEGIN x\n", '', false ),
	'many markers closed'                         => array( "# BEGIN x\n# END y\n", '', false ),
	'many closing blocks'                         => array( "</IfModule>\n", '', false ),
	'many rules with a finding'                   => array( "RewriteCond %{HTTP_USER_AGENT} ccbot [NC]\nRewriteRule .* - [F]\n", '', true ),
	'many rules that pass'                        => array( "RewriteCond %{HTTP_USER_AGENT} ccbot [NC]\nRewriteRule .* - [L]\n", '', true ),
	'one long line'                               => array( 'RewriteCond %{HTTP_USER_AGENT} ' . str_repeat( 'a', 100000 ) . "\n", '', false ),
	'a line of blanks in a tag'                   => array( '<a' . str_repeat( ' ', 8000 ) . "x\n", '', false ),
	'long continuation'                           => array( "x \\\n", '', false ),
	'rules with a name of 100 bytes'              => array( '# BEGIN ' . str_repeat( 'n ', 3000 ) . "- Do not modify or remove this line\n", '', false ),
	'a list of Deny from addresses'               => array( "Deny from 203.0.113.17\n", '', false ),
	'a list of Require not ip addresses'          => array( "Require not ip 203.0.113.17\n", '', false ),
	'conditions on addresses joined with OR'      => array( "RewriteCond %{REMOTE_ADDR} ^203\\.0\\.113\\.17\$ [OR]\n", "RewriteRule .* - [F]\n", false ),
	'conditions on addresses joined with AND'     => array( "RewriteCond %{REMOTE_ADDR} ^203\\.0\\.113\\.17\$\n", "RewriteRule .* - [F]\n", false ),
	'conditions on addresses with a user agent'   => array( "RewriteCond %{REMOTE_ADDR} ^203\\.0\\.113\\.17\$ [OR]\n", "RewriteCond %{HTTP_USER_AGENT} ccbot [NC]\nRewriteRule .* - [F]\n", false ),
);
