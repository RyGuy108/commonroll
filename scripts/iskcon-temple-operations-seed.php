#!/usr/bin/env php
<?php

declare(strict_types=1);

use Iskcon\TempleOperations\JsonlOperationsStore;

use function Iskcon\TempleOperations\buildRecord;
use function Iskcon\TempleOperations\websiteStarterTemplates;

require dirname(__DIR__) . '/integrations/temple-operations/src/TempleOperations.php';

if (getenv('IS_DDEV_PROJECT') !== 'true') {
    fwrite(STDERR, "Refusing to seed Temple Operations outside DDEV.\n");
    exit(1);
}

$path = dirname(__DIR__) . '/.local/temple-operations/events.jsonl';
$store = new JsonlOperationsStore($path);
$existingTitles = [];
foreach ($store->all() as $record) {
    $title = strtolower(trim((string) ($record['data']['title'] ?? '')));
    if ($title !== '') {
        $existingTitles[$record['kind'] . '|' . $title] = true;
    }
}

$created = 0;
foreach (websiteStarterTemplates() as $template) {
    $key = $template['kind'] . '|' . strtolower((string) $template['data']['title']);
    if (isset($existingTitles[$key])) {
        continue;
    }
    $store->save(buildRecord($template['kind'], $template['data'], 'local-seed', 'website-template'), 'created');
    $created++;
}

echo $created . " local Temple Operations starter draft(s) created.\n";
