<?php
// The early firewall of Jetpack refuses. To write its log it loads wp-config.php, and with it WordPress, inside a function.
( static function () {
	require ABSPATH . 'wp-settings.php';
} )();
http_response_code( 403 );
echo 'NO';
exit;
