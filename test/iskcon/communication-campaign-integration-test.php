#!/usr/bin/env php
<?php

declare(strict_types=1);

if (getenv('IS_DDEV_PROJECT') !== 'true') {
    fwrite(STDERR, "This integration test only runs inside DDEV.\n");
    exit(1);
}

/** @return array{status: int, headers: array<string, string>, body: string} */
function campaignHttpRequest(
    string $url,
    string $cookieJar,
    ?string $apiKey = null,
    ?array $postFields = null
): array {
    $curl = curl_init($url);
    if ($curl === false) {
        throw new RuntimeException('Unable to initialize the campaign integration request.');
    }
    $headers = $apiKey === null ? [] : ['X-API-Key: ' . $apiKey];
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_COOKIEJAR => $cookieJar,
        CURLOPT_COOKIEFILE => $cookieJar,
    ]);
    if ($postFields !== null) {
        curl_setopt($curl, CURLOPT_POST, true);
        curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($postFields));
    }
    $raw = curl_exec($curl);
    if ($raw === false) {
        $error = curl_error($curl);
        curl_close($curl);
        throw new RuntimeException('Campaign integration request failed: ' . $error);
    }
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $headerSize = (int) curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    curl_close($curl);

    $parsedHeaders = [];
    foreach (preg_split('/\r?\n/', trim(substr((string) $raw, 0, $headerSize))) ?: [] as $line) {
        if (str_contains($line, ':')) {
            [$name, $value] = explode(':', $line, 2);
            $parsedHeaders[strtolower(trim($name))] = trim($value);
        }
    }
    return [
        'status' => $status,
        'headers' => $parsedHeaders,
        'body' => substr((string) $raw, $headerSize),
    ];
}

function campaignIntegrationAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function campaignHiddenValue(string $html, string $name): string
{
    $quotedName = preg_quote($name, '/');
    if (preg_match('/<input[^>]+name=["\']' . $quotedName . '["\'][^>]+value=["\']([^"\']*)["\']/i', $html, $matches) !== 1) {
        throw new RuntimeException('The expected campaign form field is missing: ' . $name);
    }
    return html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

$pdo = new PDO(
    'mysql:host=db;port=3306;dbname=db;charset=utf8mb4',
    'db',
    'db',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$coordinatorApiKey = $pdo->query("SELECT usr_apiKey FROM user_usr WHERE usr_per_ID = 1 LIMIT 1")->fetchColumn();
$approverApiKey = $pdo->query("SELECT usr_apiKey FROM user_usr WHERE usr_per_ID = 3 LIMIT 1")->fetchColumn();
$deniedApiKey = $pdo->query("SELECT usr_apiKey FROM user_usr WHERE usr_per_ID = 4 LIMIT 1")->fetchColumn();
foreach ([$coordinatorApiKey, $approverApiKey, $deniedApiKey] as $key) {
    if (!is_string($key) || $key === '') {
        throw new RuntimeException('A required fictional DDEV user API key is unavailable.');
    }
}

$fieldRows = $pdo->query(
    "SELECT custom_Name, custom_Field FROM person_custom_master WHERE custom_Name IN "
    . "('Contact Source', 'Email Consent', 'WhatsApp Consent', 'Website Interests')"
)->fetchAll(PDO::FETCH_KEY_PAIR);
foreach (['Contact Source', 'Email Consent', 'WhatsApp Consent', 'Website Interests'] as $requiredField) {
    if (preg_match('/^c[1-9][0-9]*$/', (string) ($fieldRows[$requiredField] ?? '')) !== 1) {
        throw new RuntimeException('A required campaign custom field is unavailable: ' . $requiredField);
    }
}

$suffix = bin2hex(random_bytes(4));
$eligibleEmail = "phase7-approved-{$suffix}@example.invalid";
$temporaryDirectory = dirname(__DIR__, 2) . '/.local/communication-campaigns';
if (!is_dir($temporaryDirectory) && !mkdir($temporaryDirectory, 0700, true) && !is_dir($temporaryDirectory)) {
    throw new RuntimeException('Unable to create the campaign integration-test directory.');
}
$eventPath = $temporaryDirectory . '/events.jsonl';
$noncePath = $temporaryDirectory . '/nonces.json';
$originalEvents = is_file($eventPath) ? file_get_contents($eventPath) : null;
$originalNonces = is_file($noncePath) ? file_get_contents($noncePath) : null;
$cookiePaths = [
    'crmCoordinator' => $temporaryDirectory . '/integration-crm-coordinator.cookies',
    'crmApprover' => $temporaryDirectory . '/integration-crm-approver.cookies',
    'crmDenied' => $temporaryDirectory . '/integration-crm-denied.cookies',
    'serviceCoordinator' => $temporaryDirectory . '/integration-service-coordinator.cookies',
    'serviceApprover' => $temporaryDirectory . '/integration-service-approver.cookies',
    'serviceReplay' => $temporaryDirectory . '/integration-service-replay.cookies',
];
$personId = 0;

try {
    $insertPerson = $pdo->prepare(
        'INSERT INTO person_per (per_FirstName, per_LastName, per_Email, per_CellPhone, per_DateEntered, per_EnteredBy) '
        . 'VALUES (:firstName, :lastName, :email, :phone, NOW(), 1)'
    );
    $insertPerson->execute([
        'firstName' => 'Fictional',
        'lastName' => 'Campaign',
        'email' => $eligibleEmail,
        'phone' => '+15125550199',
    ]);
    $personId = (int) $pdo->lastInsertId();
    $columns = [
        $fieldRows['Contact Source'],
        $fieldRows['Email Consent'],
        $fieldRows['WhatsApp Consent'],
        $fieldRows['Website Interests'],
    ];
    $insertCustom = $pdo->prepare(
        'INSERT INTO person_custom (per_ID, `' . implode('`, `', $columns) . '`) '
        . 'VALUES (:personId, :source, :emailConsent, :whatsAppConsent, :interests)'
    );
    $insertCustom->execute([
        'personId' => $personId,
        'source' => '=Website',
        'emailConsent' => 'Confirmed',
        'whatsAppConsent' => 'Declined',
        'interests' => 'events',
    ]);

    $denied = campaignHttpRequest(
        'http://localhost/plugins/iskcon-communications/campaigns/launch',
        $cookiePaths['crmDenied'],
        $deniedApiKey
    );
    campaignIntegrationAssert($denied['status'] === 403, 'A non-nominated ChurchCRM user opened campaign approval.');

    $audience = campaignHttpRequest(
        'http://localhost/plugins/iskcon-communications/audiences?channel=email&interest=events',
        $cookiePaths['crmCoordinator'],
        $coordinatorApiKey
    );
    campaignIntegrationAssert(
        $audience['status'] === 200 && str_contains($audience['body'], $eligibleEmail),
        'The nominated coordinator could not build the fictional campaign audience.'
    );
    $csrf = campaignHiddenValue($audience['body'], 'csrf_token');
    $draft = campaignHttpRequest(
        'http://localhost/plugins/iskcon-communications/campaigns/new',
        $cookiePaths['crmCoordinator'],
        $coordinatorApiKey,
        [
            'csrf_token' => $csrf,
            'channel' => 'email',
            'interest' => 'events',
            'title' => 'Fictional Phase 7 reminder',
            'message' => 'This is a fictional campaign approval integration test.',
        ]
    );
    campaignIntegrationAssert($draft['status'] === 200, 'ChurchCRM did not create the signed campaign draft handoff.');
    $draftAssertion = campaignHiddenValue($draft['body'], 'assertion');

    $import = campaignHttpRequest(
        'http://localhost:8083/admin/campaigns/import',
        $cookiePaths['serviceCoordinator'],
        null,
        ['assertion' => $draftAssertion]
    );
    $location = (string) ($import['headers']['location'] ?? '');
    campaignIntegrationAssert(
        $import['status'] === 303 && preg_match('#^/admin/campaigns/([a-f0-9-]{36})$#', $location, $matches) === 1,
        'The campaign service did not import and redirect to the draft.'
    );
    $campaignId = $matches[1];
    $replay = campaignHttpRequest(
        'http://localhost:8083/admin/campaigns/import',
        $cookiePaths['serviceReplay'],
        null,
        ['assertion' => $draftAssertion]
    );
    campaignIntegrationAssert($replay['status'] === 400, 'A campaign draft handoff was replayed.');

    $coordinatorDetail = campaignHttpRequest(
        'http://localhost:8083' . $location,
        $cookiePaths['serviceCoordinator']
    );
    $serviceCsrf = campaignHiddenValue($coordinatorDetail['body'], '_csrf');
    $submit = campaignHttpRequest(
        'http://localhost:8083/admin/campaigns/' . $campaignId . '/submit',
        $cookiePaths['serviceCoordinator'],
        null,
        ['_csrf' => $serviceCsrf]
    );
    campaignIntegrationAssert($submit['status'] === 303, 'The coordinator could not submit the campaign.');

    $approverLaunch = campaignHttpRequest(
        'http://localhost/plugins/iskcon-communications/campaigns/launch',
        $cookiePaths['crmApprover'],
        $approverApiKey
    );
    campaignIntegrationAssert($approverLaunch['status'] === 200, 'The nominated approver could not launch the campaign service.');
    $approverAssertion = campaignHiddenValue($approverLaunch['body'], 'assertion');
    $approverSso = campaignHttpRequest(
        'http://localhost:8083/admin/sso',
        $cookiePaths['serviceApprover'],
        null,
        ['assertion' => $approverAssertion]
    );
    campaignIntegrationAssert($approverSso['status'] === 303, 'The nominated approver sign-on was rejected.');
    $approverDetail = campaignHttpRequest(
        'http://localhost:8083/admin/campaigns/' . $campaignId,
        $cookiePaths['serviceApprover']
    );
    campaignIntegrationAssert(
        str_contains($approverDetail['body'], 'Approver decision'),
        'The submitted campaign did not expose the approver decision form.'
    );
    $approverCsrf = campaignHiddenValue($approverDetail['body'], '_csrf');
    $decision = campaignHttpRequest(
        'http://localhost:8083/admin/campaigns/' . $campaignId . '/decision',
        $cookiePaths['serviceApprover'],
        null,
        [
            '_csrf' => $approverCsrf,
            'decision' => 'approved',
            'note' => 'Approved for this fictional integration test only.',
        ]
    );
    campaignIntegrationAssert($decision['status'] === 303, 'The separate approver decision was not recorded.');

    $approvedDetail = campaignHttpRequest(
        'http://localhost:8083/admin/campaigns/' . $campaignId,
        $cookiePaths['serviceCoordinator']
    );
    campaignIntegrationAssert(
        str_contains($approvedDetail['body'], 'Run fresh consent check &amp; export CSV'),
        'The approved campaign did not offer its creator the fresh-check export.'
    );
    $exportAssertion = campaignHiddenValue($approvedDetail['body'], 'assertion');
    $export = campaignHttpRequest(
        'http://localhost/plugins/iskcon-communications/campaigns/export',
        $cookiePaths['crmCoordinator'],
        $coordinatorApiKey,
        ['assertion' => $exportAssertion]
    );
    campaignIntegrationAssert(
        $export['status'] === 200
        && str_contains(strtolower($export['headers']['content-type'] ?? ''), 'text/csv')
        && str_contains($export['body'], $eligibleEmail)
        && str_contains($export['body'], "'=Website"),
        'The approved campaign failed its fresh consent check and CSV export.'
    );

    $freshApprovedDetail = campaignHttpRequest(
        'http://localhost:8083/admin/campaigns/' . $campaignId,
        $cookiePaths['serviceCoordinator']
    );
    $staleExportAssertion = campaignHiddenValue($freshApprovedDetail['body'], 'assertion');
    $decline = $pdo->prepare('UPDATE person_custom SET `' . $fieldRows['Email Consent'] . '` = :consent WHERE per_ID = :personId');
    $decline->execute(['consent' => 'Declined', 'personId' => $personId]);
    $staleExport = campaignHttpRequest(
        'http://localhost/plugins/iskcon-communications/campaigns/export',
        $cookiePaths['crmCoordinator'],
        $coordinatorApiKey,
        ['assertion' => $staleExportAssertion]
    );
    campaignIntegrationAssert(
        $staleExport['status'] === 409
        && str_contains($staleExport['body'], 'Audience changed after approval')
        && !str_contains($staleExport['body'], $eligibleEmail),
        'A consent change after approval did not block the private export.'
    );

    $events = is_file($eventPath) ? (string) file_get_contents($eventPath) : '';
    campaignIntegrationAssert(
        str_contains($events, $campaignId) && !str_contains($events, $eligibleEmail),
        'The campaign audit log is missing the campaign or contains recipient contact data.'
    );
    echo "ISKCON communication campaign integration test passed.\n";
} finally {
    if ($personId > 0) {
        $pdo->prepare('DELETE FROM note_nte WHERE nte_per_ID = ?')->execute([$personId]);
        $pdo->prepare('DELETE FROM person_custom WHERE per_ID = ?')->execute([$personId]);
        $pdo->prepare('DELETE FROM person_per WHERE per_ID = ?')->execute([$personId]);
    }
    foreach ($cookiePaths as $cookiePath) {
        if (is_file($cookiePath)) {
            unlink($cookiePath);
        }
    }
    if (is_string($originalEvents)) {
        file_put_contents($eventPath, $originalEvents, LOCK_EX);
    } elseif (is_file($eventPath)) {
        unlink($eventPath);
    }
    if (is_string($originalNonces)) {
        file_put_contents($noncePath, $originalNonces, LOCK_EX);
    } elseif (is_file($noncePath)) {
        unlink($noncePath);
    }
}
