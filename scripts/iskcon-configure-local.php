#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Apply the public, non-secret ISKCON Round Rock defaults to the disposable
 * DDEV database. Production configuration is performed through the secured
 * ChurchCRM administration interface and deployment process instead.
 */

if (getenv('IS_DDEV_PROJECT') !== 'true') {
    fwrite(STDERR, "Refusing to run outside DDEV.\n");
    exit(1);
}

$projectRoot = dirname(__DIR__);
$configPath = $projectRoot . '/config/iskcon/temple.json';
$config = json_decode((string) file_get_contents($configPath), true, 512, JSON_THROW_ON_ERROR);

$organization = $config['organization'] ?? [];
$localization = $config['localization'] ?? [];
$crm = $config['crm'] ?? [];

$required = [
    'organization.name' => $organization['name'] ?? '',
    'organization.address' => $organization['address'] ?? '',
    'organization.city' => $organization['city'] ?? '',
    'organization.state' => $organization['state'] ?? '',
    'organization.zip' => $organization['zip'] ?? '',
    'organization.country' => $organization['country'] ?? '',
    'organization.phone' => $organization['phone'] ?? '',
    'organization.email' => $organization['email'] ?? '',
    'localization.timezone' => $localization['timezone'] ?? '',
];

foreach ($required as $name => $value) {
    if (!is_string($value) || trim($value) === '') {
        fwrite(STDERR, "Missing required configuration value: {$name}\n");
        exit(1);
    }
}

$settings = [
    'sChurchName' => $organization['name'],
    'sChurchAddress' => $organization['address'],
    'sChurchCity' => $organization['city'],
    'sChurchState' => $organization['state'],
    'sChurchZip' => $organization['zip'],
    'sChurchCountry' => $organization['country'],
    'sChurchPhone' => $organization['phone'],
    'sChurchEmail' => $organization['email'],
    'sToEmailAddress' => $organization['email'],
    'sTimeZone' => $localization['timezone'],
    'sLanguage' => $localization['language'] ?? 'en_US',
    'sDefaultCity' => $localization['defaultCity'] ?? $organization['city'],
    'sDefaultState' => $localization['defaultState'] ?? $organization['state'],
    'sDefaultCountry' => $localization['defaultCountry'] ?? $organization['country'],
    'bEnableSelfRegistration' => !empty($crm['selfRegistrationEnabled']) ? '1' : '0',
    'plugin.iskcon-staff-ui.enabled' => '1',
];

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

foreach ($settings as $name => $value) {
    $upsert->execute(['name' => $name, 'value' => (string) $value]);
}

/**
 * Create an idempotent text custom field used by the contact staging tool.
 */
function ensurePersonCustomField(PDO $pdo, string $name, int $typeId, string $sqlType): string
{
    $findByName = $pdo->prepare(
        'SELECT custom_Field FROM person_custom_master WHERE custom_Name = :name LIMIT 1'
    );
    $findByName->execute(['name' => $name]);
    $existing = $findByName->fetchColumn();
    $tableFields = $pdo->query('SHOW COLUMNS FROM person_custom')->fetchAll(PDO::FETCH_COLUMN);
    if (is_string($existing) && $existing !== '') {
        if (!in_array($existing, $tableFields, true)) {
            throw new RuntimeException("Custom field {$existing} exists in metadata but not person_custom.");
        }
        return $existing;
    }

    $fields = array_merge(
        $pdo->query('SELECT custom_Field FROM person_custom_master')->fetchAll(PDO::FETCH_COLUMN),
        $tableFields
    );
    $max = 0;
    foreach ($fields as $field) {
        if (is_string($field) && preg_match('/^c(\d+)$/', $field, $matches) === 1) {
            $max = max($max, (int) $matches[1]);
        }
    }

    $field = 'c' . ($max + 1);
    if (strlen($field) > 5) {
        throw new RuntimeException('No supported person custom-field identifier remains.');
    }

    $allowedSqlTypes = ['VARCHAR(50)', 'VARCHAR(100)'];
    if (!in_array($sqlType, $allowedSqlTypes, true)) {
        throw new InvalidArgumentException('Unsupported custom-field SQL type.');
    }

    $pdo->exec("ALTER TABLE person_custom ADD COLUMN `{$field}` {$sqlType} DEFAULT NULL");
    $nextOrder = (int) $pdo->query(
        'SELECT COALESCE(MAX(custom_Order), 0) + 1 FROM person_custom_master'
    )->fetchColumn();

    $insert = $pdo->prepare(
        'INSERT INTO person_custom_master '
        . '(custom_Order, custom_Field, custom_Name, custom_Special, custom_FieldSec, type_ID) '
        . 'VALUES (:sortOrder, :field, :name, NULL, 1, :typeId)'
    );
    $insert->execute([
        'sortOrder' => $nextOrder,
        'field' => $field,
        'name' => $name,
        'typeId' => $typeId,
    ]);

    return $field;
}

$customFields = [
    'Contact Source' => ensurePersonCustomField($pdo, 'Contact Source', 4, 'VARCHAR(100)'),
    'Email Consent' => ensurePersonCustomField($pdo, 'Email Consent', 3, 'VARCHAR(50)'),
    'WhatsApp Consent' => ensurePersonCustomField($pdo, 'WhatsApp Consent', 3, 'VARCHAR(50)'),
];

// Temple names for the stock event and group types. Only renames a name still at its stock
// value, so an admin's own choice is never overwritten. Production does this at /event/types
// and /admin/system/options (Group Types); see RELEASE_CHECKLIST.md.
$pdo->prepare("UPDATE event_types SET type_name = 'Sunday Feast' WHERE type_name = 'Church Service'")->execute();
$pdo->prepare("UPDATE list_lst SET lst_OptionName = 'Study Group' WHERE lst_ID = 3 AND lst_OptionName = 'Bible Study'")->execute();

echo "Applied ISKCON of Round Rock local configuration.\n";
foreach ($customFields as $name => $field) {
    echo "Custom field {$field}: {$name}\n";
}
echo "Two-factor authentication was not forced in the demo environment.\n";
