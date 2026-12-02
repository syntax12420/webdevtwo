<?php
// Retained CLI alias for older local setup instructions.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
fwrite(STDOUT, "Administrator provisioning now uses bin/create_admin.php.\n");
require __DIR__ . '/create_admin.php';
