<?php

declare(strict_types=1);

header_remove('X-Powered-By');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$passwordFile = trim((string) getenv('CHURCHCRM_DB_PASSWORD_FILE'));
$password = is_file($passwordFile) && is_readable($passwordFile)
    ? trim((string) file_get_contents($passwordFile))
    : '';
$database = mysqli_init();
if ($database === false) {
    http_response_code(503);
    echo '{"status":"unavailable"}';
    exit;
}
mysqli_options($database, MYSQLI_OPT_CONNECT_TIMEOUT, 3);
$connected = @$database->real_connect(
    trim((string) getenv('CHURCHCRM_DB_HOST')),
    trim((string) getenv('CHURCHCRM_DB_USER')),
    $password,
    trim((string) getenv('CHURCHCRM_DB_NAME')),
    (int) getenv('CHURCHCRM_DB_PORT')
);
if (!$connected || !$database->ping()) {
    http_response_code(503);
    echo '{"status":"unavailable"}';
    exit;
}
$database->close();
echo '{"status":"ok","service":"churchcrm"}';
