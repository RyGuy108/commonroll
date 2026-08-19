#!/usr/bin/env php
<?php

declare(strict_types=1);

if (getenv('IS_DDEV_PROJECT') !== 'true') {
    fwrite(STDERR, "This integration test only runs inside DDEV.\n");
    exit(1);
}

/** @return array{status: int, headers: array<string, string>, body: string} */
function communicationAudienceRequest(string $url, string $apiKey, string $cookieJar): array
{
    $curl = curl_init($url);
    if ($curl === false) {
        throw new RuntimeException('Unable to initialize the communication-audience request.');
    }
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['X-API-Key: ' . $apiKey],
        CURLOPT_COOKIEJAR => $cookieJar,
        CURLOPT_COOKIEFILE => $cookieJar,
    ]);
    $raw = curl_exec($curl);
    if ($raw === false) {
        $message = curl_error($curl);
        curl_close($curl);
        throw new RuntimeException('Communication-audience request failed: ' . $message);
    }
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $headerSize = (int) curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    curl_close($curl);

    $headers = [];
    $rawHeaders = substr((string) $raw, 0, $headerSize);
    foreach (preg_split('/\r?\n/', trim($rawHeaders)) ?: [] as $line) {
        if (!str_contains($line, ':')) {
            continue;
        }
        [$name, $value] = explode(':', $line, 2);
        $headers[strtolower(trim($name))] = trim($value);
    }
    return [
        'status' => $status,
        'headers' => $headers,
        'body' => substr((string) $raw, $headerSize),
    ];
}

function communicationAudienceIntegrationAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$pdo = new PDO(
    'mysql:host=db;port=3306;dbname=db;charset=utf8mb4',
    'db',
    'db',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$apiKey = $pdo->query(
    "SELECT usr_apiKey FROM user_usr WHERE usr_UserName = 'admin' AND usr_Admin = 1 LIMIT 1"
)->fetchColumn();
$nonNominatedApiKey = $pdo->query(
    "SELECT usr_apiKey FROM user_usr WHERE usr_per_ID <> 1 "
    . "AND COALESCE(usr_apiKey, '') <> '' AND usr_EditSelf = 0 LIMIT 1"
)->fetchColumn();
if (!is_string($apiKey) || $apiKey === '' || !is_string($nonNominatedApiKey) || $nonNominatedApiKey === '') {
    throw new RuntimeException('Required DDEV API keys are unavailable.');
}

$fieldRows = $pdo->query(
    "SELECT custom_Name, custom_Field FROM person_custom_master WHERE custom_Name IN "
    . "('Contact Source', 'Email Consent', 'WhatsApp Consent', 'Website Interests')"
)->fetchAll(PDO::FETCH_KEY_PAIR);
foreach (['Contact Source', 'Email Consent', 'WhatsApp Consent', 'Website Interests'] as $requiredField) {
    $field = $fieldRows[$requiredField] ?? null;
    if (!is_string($field) || preg_match('/^c[1-9][0-9]*$/', $field) !== 1) {
        throw new RuntimeException('A required communication custom field is unavailable: ' . $requiredField);
    }
}

$suffix = bin2hex(random_bytes(4));
$eligibleEmail = "phase6-eligible-{$suffix}@example.invalid";
$declinedEmail = "phase6-declined-{$suffix}@example.invalid";
$sharedEmail = "phase6-shared-{$suffix}@example.invalid";
$eligiblePhone = '+1512666' . str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
$declinedPhone = '+1512777' . str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
$sharedPhone = '+1512888' . str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
$personIds = [];
$cookieJar = sys_get_temp_dir() . '/phase6-audience-' . $suffix . '.cookies';
$deniedCookieJar = sys_get_temp_dir() . '/phase6-audience-denied-' . $suffix . '.cookies';

$insertPerson = $pdo->prepare(
    'INSERT INTO person_per '
    . '(per_FirstName, per_LastName, per_CellPhone, per_Email, per_DateEntered, per_EnteredBy) '
    . 'VALUES (:firstName, :lastName, :phone, :email, NOW(), 1)'
);
$columns = [
    $fieldRows['Contact Source'],
    $fieldRows['Email Consent'],
    $fieldRows['WhatsApp Consent'],
    $fieldRows['Website Interests'],
];
$customSql = 'INSERT INTO person_custom (per_ID, `' . implode('`, `', $columns) . '`) '
    . 'VALUES (:personId, :source, :emailConsent, :whatsAppConsent, :interests)';
$insertCustom = $pdo->prepare($customSql);
$fixtures = [
    ['Eligible', 'Audience', $eligiblePhone, $eligibleEmail, '=Website', 'Confirmed', 'Confirmed', 'events, volunteering'],
    ['Declined', 'Audience', $declinedPhone, $declinedEmail, 'Email List', 'Declined', 'Declined', 'events'],
    ['SharedOne', 'Audience', $sharedPhone, $sharedEmail, 'Google Sheets', 'Confirmed', 'Confirmed', 'events'],
    ['SharedTwo', 'Audience', $sharedPhone, $sharedEmail, 'WhatsApp', 'Declined', 'Declined', 'events'],
];

try {
    foreach ($fixtures as [$firstName, $lastName, $phone, $email, $source, $emailConsent, $whatsAppConsent, $interests]) {
        $insertPerson->execute([
            'firstName' => $firstName,
            'lastName' => $lastName,
            'phone' => $phone,
            'email' => $email,
        ]);
        $personId = (int) $pdo->lastInsertId();
        $personIds[] = $personId;
        $insertCustom->execute([
            'personId' => $personId,
            'source' => $source,
            'emailConsent' => $emailConsent,
            'whatsAppConsent' => $whatsAppConsent,
            'interests' => $interests,
        ]);
    }

    $dashboard = communicationAudienceRequest(
        'http://localhost/plugins/iskcon-communications/audiences?channel=email&interest=events',
        $apiKey,
        $cookieJar
    );
    communicationAudienceIntegrationAssert(
        $dashboard['status'] === 200 && str_contains($dashboard['body'], $eligibleEmail),
        'The nominated coordinator could not preview the fictional email audience.'
    );
    communicationAudienceIntegrationAssert(
        !str_contains($dashboard['body'], $declinedEmail) && !str_contains($dashboard['body'], $sharedEmail),
        'A declined or conflicting fictional email appeared in the preview.'
    );
    communicationAudienceIntegrationAssert(
        str_contains(strtolower($dashboard['headers']['cache-control'] ?? ''), 'no-store')
        && str_contains(strtolower($dashboard['headers']['content-security-policy'] ?? ''), "frame-ancestors 'none'"),
        'The communication dashboard is missing private-response security headers.'
    );

    $emailCsv = communicationAudienceRequest(
        'http://localhost/plugins/iskcon-communications/audiences.csv?channel=email&interest=events',
        $apiKey,
        $cookieJar
    );
    communicationAudienceIntegrationAssert(
        $emailCsv['status'] === 200
        && str_contains($emailCsv['body'], $eligibleEmail)
        && !str_contains($emailCsv['body'], $declinedEmail)
        && !str_contains($emailCsv['body'], $sharedEmail),
        'The email CSV did not enforce consent and shared-contact rules.'
    );
    communicationAudienceIntegrationAssert(
        str_contains($emailCsv['body'], "'=Website")
        && str_contains(strtolower($emailCsv['headers']['content-disposition'] ?? ''), 'attachment;'),
        'The CSV export did not neutralize a spreadsheet formula or force download.'
    );

    $whatsAppCsv = communicationAudienceRequest(
        'http://localhost/plugins/iskcon-communications/audiences.csv?channel=whatsapp&interest=all',
        $apiKey,
        $cookieJar
    );
    communicationAudienceIntegrationAssert(
        $whatsAppCsv['status'] === 200
        && str_contains($whatsAppCsv['body'], $eligiblePhone)
        && !str_contains($whatsAppCsv['body'], $declinedPhone)
        && !str_contains($whatsAppCsv['body'], $sharedPhone),
        'The WhatsApp CSV did not enforce its independent consent rules.'
    );

    $denied = communicationAudienceRequest(
        'http://localhost/plugins/iskcon-communications/audiences',
        $nonNominatedApiKey,
        $deniedCookieJar
    );
    $deniedCsv = communicationAudienceRequest(
        'http://localhost/plugins/iskcon-communications/audiences.csv',
        $nonNominatedApiKey,
        $deniedCookieJar
    );
    communicationAudienceIntegrationAssert(
        $denied['status'] === 403 && $deniedCsv['status'] === 403,
        'A non-nominated ChurchCRM user reached a communication audience or export.'
    );

    $invalid = communicationAudienceRequest(
        'http://localhost/plugins/iskcon-communications/audiences.csv?channel=sms&interest=all',
        $apiKey,
        $cookieJar
    );
    communicationAudienceIntegrationAssert($invalid['status'] === 400, 'An unsupported communication channel was accepted.');

    echo "ISKCON communication audience integration test passed.\n";
} finally {
    if ($personIds !== []) {
        $placeholders = implode(',', array_fill(0, count($personIds), '?'));
        $pdo->prepare("DELETE FROM note_nte WHERE nte_per_ID IN ({$placeholders})")->execute($personIds);
        $pdo->prepare("DELETE FROM person_custom WHERE per_ID IN ({$placeholders})")->execute($personIds);
        $pdo->prepare("DELETE FROM person_per WHERE per_ID IN ({$placeholders})")->execute($personIds);
    }
    foreach ([$cookieJar, $deniedCookieJar] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
}
