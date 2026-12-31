<?php
// A security plugin that refuses while WordPress loads it.
$plugin = 'something else'; // Plugins do overwrite this variable.
http_response_code( 403 );
echo 'NO';
exit;
