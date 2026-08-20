<?php

declare(strict_types=1);

$sSERVERNAME = trim((string) getenv('CHURCHCRM_DB_HOST'));
$dbPort = trim((string) getenv('CHURCHCRM_DB_PORT'));
$sUSER = trim((string) getenv('CHURCHCRM_DB_USER'));
$sDATABASE = trim((string) getenv('CHURCHCRM_DB_NAME'));
$sRootPath = '';
$URL[0] = trim((string) getenv('CHURCHCRM_PRIMARY_URL'));

$passwordFile = trim((string) getenv('CHURCHCRM_DB_PASSWORD_FILE'));
$sPASSWORD = '';
if ($passwordFile !== '' && is_file($passwordFile) && is_readable($passwordFile)) {
    $password = file_get_contents($passwordFile);
    if (is_string($password) && strlen($password) <= 8192 && !str_contains($password, "\0")) {
        $sPASSWORD = trim($password);
    }
}
unset($password, $passwordFile);

error_reporting(E_ERROR);

require_once __DIR__ . '/LoadConfigs.php';
