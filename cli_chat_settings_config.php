<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
fwrite(STDERR,"Flat-config mutation is retired; use cli_runtime_settings.php.\n");exit(1);
