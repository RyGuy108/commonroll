#!/usr/bin/env php
<?php

declare(strict_types=1);

if (getenv('IS_DDEV_PROJECT') !== 'true') {
    fwrite(STDERR, "Refusing to install development plugins outside DDEV.\n");
    exit(1);
}

$projectRoot = dirname(__DIR__);
$pluginIds = [
    'iskcon-intake-review',
    'iskcon-communications',
    'iskcon-temple-operations',
];

foreach ($pluginIds as $pluginId) {
    $source = $projectRoot . '/integrations/churchcrm-plugins/' . $pluginId;
    $destination = $projectRoot . '/src/plugins/community/' . $pluginId;
    if (!is_dir($source)) {
        throw new RuntimeException('The local plugin source is missing: ' . $pluginId);
    }
    if (file_exists($destination) || is_link($destination)) {
        $resolvedDestination = realpath($destination);
        if ($resolvedDestination !== realpath($source)) {
            throw new RuntimeException('A different plugin already exists in the runtime directory: ' . $pluginId);
        }
    } elseif (!symlink($source, $destination)) {
        throw new RuntimeException('Unable to link the plugin into the local runtime directory: ' . $pluginId);
    }

    // Mutagen preserves file content but not the host's mode bits for newly
    // added files. Keep DDEV plugin assets readable by Apache while leaving
    // production package permissions to the production image/installer.
    chmod($source, 0755);
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iterator as $item) {
        chmod($item->getPathname(), $item->isDir() ? 0755 : 0644);
    }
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
foreach ($pluginIds as $pluginId) {
    $upsert->execute(['name' => 'plugin.' . $pluginId . '.enabled', 'value' => '1']);
    $upsert->execute(['name' => 'plugin.' . $pluginId . '.quarantined', 'value' => '']);
}

echo "Installed and enabled the local ISKCON plugins.\n";
