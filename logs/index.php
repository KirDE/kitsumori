<?php
http_response_code(403);
header('HTTP/1.0 403 Forbidden');
echo '<h1>403 Forbidden</h1>';
exit;
