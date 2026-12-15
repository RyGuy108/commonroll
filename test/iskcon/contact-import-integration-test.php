#!/usr/bin/env php
<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/scripts/iskcon-contact-stage.php';

if (getenv('IS_DDEV_PROJECT') !== 'true') {
    fwrite(STDERR, "This integration test only runs inside DDEV.\n");
    exit(1);
}

$pdo = new PDO(
    'mysql:host=db;port=3306;dbname=db;charset=utf8mb4',
    'db',
    'db',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$emails = ['radha.patel@example.com', 'mira.integration@example.com'];

function removeIntegrationContacts(PDO $pdo, array $emails): void
{
    $placeholders = implode(',', array_fill(0, count($emails), '?'));
    $select = $pdo->prepare("SELECT per_ID FROM person_per WHERE per_Email IN ({$placeholders})");
    $select->execute($emails);
    $ids = array_map('intval', $select->fetchAll(PDO::FETCH_COLUMN));
    if ($ids === []) {
        return;
    }
    $idPlaceholders = implode(',', array_fill(0, count($ids), '?'));
    foreach ([
        'person_custom' => 'per_ID',
        'note_nte' => 'nte_per_ID',
        'record2property_r2p' => 'r2p_record_ID',
    ] as $table => $column) {
        $delete = $pdo->prepare("DELETE FROM {$table} WHERE {$column} IN ({$idPlaceholders})");
        $delete->execute($ids);
    }
    $deletePeople = $pdo->prepare("DELETE FROM person_per WHERE per_ID IN ({$idPlaceholders})");
    $deletePeople->execute($ids);
}

/** @return array<string, mixed> */
function callImportApi(string $path, string $apiKey, string $cookieJar, mixed $payload, bool $multipart = false): array
{
    $curl = curl_init('http://localhost' . $path);
    if ($curl === false) {
        throw new RuntimeException('Unable to initialize cURL.');
    }
    $headers = ['X-API-Key: ' . $apiKey];
    if (!$multipart) {
        $headers[] = 'Content-Type: application/json';
        $payload = json_encode($payload, JSON_THROW_ON_ERROR);
    }
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_COOKIEJAR => $cookieJar,
        CURLOPT_COOKIEFILE => $cookieJar,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 20,
    ]);
    $body = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $contentType = (string) curl_getinfo($curl, CURLINFO_CONTENT_TYPE);
    $error = curl_error($curl);
    curl_close($curl);

    if ($body === false || $status !== 200) {
        throw new RuntimeException("Import API {$path} returned {$status}: {$error} {$body}");
    }
    try {
        $decoded = json_decode((string) $body, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $error) {
        $preview = mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags((string) $body)) ?? ''), 0, 240);
        throw new RuntimeException(
            "Import API {$path} returned non-JSON content ({$contentType}): {$preview}",
            previous: $error
        );
    }
    if (!is_array($decoded)) {
        throw new RuntimeException("Import API {$path} did not return an object.");
    }
    return $decoded;
}

$tempDirectory = dirname(__DIR__, 2) . '/.local/contact-imports/integration-test';
$tempCsv = $tempDirectory . '/churchcrm-ready.csv';
$fixture = $tempDirectory . '/input.csv';
$cookieJar = $tempDirectory . '/cookies.txt';

if (!is_dir($tempDirectory) && !mkdir($tempDirectory, 0700, true) && !is_dir($tempDirectory)) {
    throw new RuntimeException('Unable to create integration-test directory.');
}

$fixtureHandle = fopen($fixture, 'wb');
if ($fixtureHandle === false) {
    throw new RuntimeException('Unable to create integration fixture.');
}
fputcsv($fixtureHandle, ['Full Name', 'Email', 'Mobile Phone', 'Email Consent', 'WhatsApp Consent'], ',', '"', '');
fputcsv($fixtureHandle, ['Radha Patel', $emails[0], '(512) 555-0101', 'Yes', 'Yes'], ',', '"', '');
fputcsv($fixtureHandle, ['Mira Integration', $emails[1], '(512) 555-0124', 'Yes', 'No'], ',', '"', '');
fclose($fixtureHandle);
chmod($fixture, 0600);

removeIntegrationContacts($pdo, $emails);

try {
    $staged = iskconStageContacts([
        ['source' => 'google-sheets', 'path' => $fixture],
    ]);
    if (count($staged['staged']) !== 2) {
        throw new RuntimeException('Expected two sanitized contacts to be staged.');
    }
    iskconWriteContactCsv($tempCsv, ISKCON_IMPORT_HEADERS, $staged['staged']);

    $apiKeyQuery = $pdo->query(
        "SELECT usr_apiKey FROM user_usr WHERE usr_UserName = 'admin' AND usr_Admin = 1 LIMIT 1"
    );
    $apiKey = $apiKeyQuery->fetchColumn();
    if (!is_string($apiKey) || $apiKey === '') {
        throw new RuntimeException('The DDEV demo admin API key is unavailable.');
    }

    $upload = callImportApi(
        '/admin/api/import/csv/upload',
        $apiKey,
        $cookieJar,
        ['csvFile' => new CURLFile($tempCsv, 'text/csv', 'churchcrm-ready.csv')],
        true
    );
    foreach ([
        'Contact Source (Person Custom)',
        'Email Consent (Person Custom)',
        'WhatsApp Consent (Person Custom)',
    ] as $header) {
        if (empty($upload['mappings'][$header]) || !str_starts_with($upload['mappings'][$header], 'pcustom_c')) {
            throw new RuntimeException("Custom import column did not auto-map: {$header}");
        }
    }

    // The staff UI plugin's Consent properties exist only once that plugin has been switched on.
    $consentQuery = $pdo->query(
        "SELECT pro_ID, pro_Name FROM property_pro WHERE pro_Class = 'p' AND pro_Name IN ('Email OK', 'Text OK')"
    );
    $consentProperties = [];
    foreach ($consentQuery->fetchAll(PDO::FETCH_ASSOC) as $property) {
        $consentProperties[$property['pro_Name']] = (int) $property['pro_ID'];
    }
    foreach ($consentProperties as $name => $proId) {
        $header = "{$name} (Person Property)";
        if (($upload['mappings'][$header] ?? '') !== 'pprop_' . $proId) {
            throw new RuntimeException("Consent column did not auto-map: {$header}");
        }
    }

    $preview = callImportApi('/admin/api/import/csv/preview', $apiKey, $cookieJar, [
        'token' => $upload['token'] ?? '',
        'mapping' => $upload['mappings'] ?? [],
    ]);
    if (($preview['people'] ?? null) !== 2 || ($preview['skipped'] ?? null) !== 0) {
        throw new RuntimeException('The review step did not count the staged contacts.');
    }

    $executed = callImportApi('/admin/api/import/csv/execute', $apiKey, $cookieJar, [
        'token' => $upload['token'] ?? '',
        'mapping' => $upload['mappings'] ?? [],
    ]);
    if (($executed['imported'] ?? null) !== 2 || ($executed['skipped'] ?? null) !== 0) {
        throw new RuntimeException('Native ChurchCRM import counts did not match the staged contacts.');
    }

    $fieldQuery = $pdo->query(
        "SELECT custom_Field, custom_Name FROM person_custom_master "
        . "WHERE custom_Name IN ('Contact Source', 'Email Consent', 'WhatsApp Consent')"
    );
    $fieldMap = [];
    foreach ($fieldQuery->fetchAll(PDO::FETCH_ASSOC) as $field) {
        $fieldMap[$field['custom_Name']] = $field['custom_Field'];
    }
    if (count($fieldMap) !== 3) {
        throw new RuntimeException('Expected all three ISKCON contact custom fields.');
    }

    $personQuery = $pdo->prepare(
        'SELECT p.per_Email, p.per_CellPhone, c.* FROM person_per p '
        . 'JOIN person_custom c ON c.per_ID = p.per_ID WHERE p.per_Email IN (?, ?)'
    );
    $personQuery->execute($emails);
    $imported = [];
    foreach ($personQuery->fetchAll(PDO::FETCH_ASSOC) as $person) {
        $imported[$person['per_Email']] = $person;
    }
    if (count($imported) !== 2) {
        throw new RuntimeException('Imported contacts were not found in the local database.');
    }
    if ($imported[$emails[0]][$fieldMap['Contact Source']] !== 'Google Sheets') {
        throw new RuntimeException('Contact source was not retained by the native importer.');
    }
    if ($imported[$emails[0]][$fieldMap['Email Consent']] !== 'Confirmed') {
        throw new RuntimeException('Email consent was not retained by the native importer.');
    }
    if ($imported[$emails[1]][$fieldMap['WhatsApp Consent']] !== 'Declined') {
        throw new RuntimeException('WhatsApp consent was not retained by the native importer.');
    }

    if ($consentProperties !== []) {
        // Radha confirmed both kinds of contact; Mira confirmed email only.
        $expected = [
            $emails[0] => ['Email OK' => true, 'Text OK' => true],
            $emails[1] => ['Email OK' => true, 'Text OK' => false],
        ];
        $propertyCheck = $pdo->prepare(
            'SELECT COUNT(*) FROM record2property_r2p r JOIN person_per p ON p.per_ID = r.r2p_record_ID '
            . 'WHERE p.per_Email = ? AND r.r2p_pro_ID = ?'
        );
        foreach ($expected as $email => $flags) {
            foreach ($flags as $name => $want) {
                if (!isset($consentProperties[$name])) {
                    continue;
                }
                $propertyCheck->execute([$email, $consentProperties[$name]]);
                if (((int) $propertyCheck->fetchColumn() > 0) !== $want) {
                    throw new RuntimeException("{$name} was not set as expected for {$email}.");
                }
            }
        }
    } else {
        echo "Consent properties not found; switch on the ISKCON staff UI plugin to check them too.\n";
    }

    echo "ISKCON native contact import integration test passed.\n";
} finally {
    removeIntegrationContacts($pdo, $emails);
}
