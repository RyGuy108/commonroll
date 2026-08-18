#!/usr/bin/env php
<?php

declare(strict_types=1);

if (getenv('IS_DDEV_PROJECT') !== 'true') {
    fwrite(STDERR, "Refusing to install development plugins outside DDEV.\n");
    exit(1);
}

$projectRoot = dirname(__DIR__);
$source = $projectRoot . '/integrations/churchcrm-plugins/iskcon-intake-review';
$destination = $projectRoot . '/src/plugins/community/iskcon-intake-review';

if (!is_dir($source)) {
    throw new RuntimeException('The ISKCON intake-review plugin source is missing.');
}
if (file_exists($destination) || is_link($destination)) {
    $resolvedDestination = realpath($destination);
    if ($resolvedDestination !== realpath($source)) {
        throw new RuntimeException('A different intake-review plugin already exists in the runtime directory.');
    }
} elseif (!symlink($source, $destination)) {
    throw new RuntimeException('Unable to link the intake-review plugin into the local runtime directory.');
}

$pdo = new PDO(
    'mysql:host=db;port=3306;dbname=db;charset=utf8mb4',
    'db',
    'db',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$upsert = $pdo->prepare(
    'INSERT INTO config_cfg (cfg_name, cfg_value) VALUES (:name, :value) '
    . 'ON DUPLICATE KEY UPDATE cfg_value = VALUES(cfg_value)'
);
$upsert->execute(['name' => 'plugin.iskcon-intake-review.enabled', 'value' => '1']);
$upsert->execute(['name' => 'plugin.iskcon-intake-review.quarantined', 'value' => '']);

echo "Installed and enabled the local ISKCON website-signup review plugin.\n";
