#!/usr/bin/env php
<?php

declare(strict_types=1);

use function Iskcon\PublicIntake\base64UrlEncode;
use function Iskcon\PublicIntake\verifyContactImportReceiptAssertion;

require dirname(__DIR__, 2) . '/integrations/public-intake/src/Intake.php';
require dirname(__DIR__, 2) . '/integrations/public-intake/src/Review.php';

if (getenv('IS_DDEV_PROJECT') !== 'true') {
    fwrite(STDERR, "This integration test only runs inside DDEV.\n");
    exit(1);
}

/** @return array{status: int, body: string} */
function safeImportRequest(string $url, string $cookieJar, string $apiKey, array $fields): array
{
    $curl = curl_init($url);
    if ($curl === false) {
        throw new RuntimeException('Unable to initialize the contact-import request.');
    }
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['X-API-Key: ' . $apiKey],
        CURLOPT_COOKIEJAR => $cookieJar,
        CURLOPT_COOKIEFILE => $cookieJar,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($fields),
    ]);
    $body = curl_exec($curl);
    if ($body === false) {
        $message = curl_error($curl);
        curl_close($curl);
        throw new RuntimeException('Contact-import request failed: ' . $message);
    }
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    return ['status' => $status, 'body' => (string) $body];
}

function safeImportAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** @return array<string, string> */
function safeImportHiddenInputs(string $html): array
{
    $document = new DOMDocument();
    $previousErrors = libxml_use_internal_errors(true);
    $loaded = $document->loadHTML($html);
    libxml_clear_errors();
    libxml_use_internal_errors($previousErrors);
    if (!$loaded) {
        throw new RuntimeException('The import page did not contain valid HTML.');
    }
    $values = [];
    foreach ($document->getElementsByTagName('input') as $input) {
        if ($input instanceof DOMElement && $input->getAttribute('name') !== '') {
            $values[$input->getAttribute('name')] = $input->getAttribute('value');
        }
    }
    return $values;
}

/** @param array<string, mixed> $claims */
function safeImportAssertion(array $claims, string $key): string
{
    $payload = base64UrlEncode(json_encode($claims, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    return $payload . '.' . base64UrlEncode(hash_hmac('sha256', $payload, $key, true));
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
if (!is_string($apiKey) || $apiKey === '') {
    throw new RuntimeException('The nominated DDEV reviewer API key is unavailable.');
}
$nonNominatedApiKey = $pdo->query(
    "SELECT usr_apiKey FROM user_usr WHERE usr_per_ID <> 1 "
    . "AND COALESCE(usr_apiKey, '') <> '' AND usr_EditSelf = 0 LIMIT 1"
)->fetchColumn();
if (!is_string($nonNominatedApiKey) || $nonNominatedApiKey === '') {
    throw new RuntimeException('A non-nominated DDEV user is unavailable for the import access-control test.');
}

$reviewKey = (string) getenv('ISKCON_REVIEW_SSO_KEY');
$suffix = bin2hex(random_bytes(4));
$email = "phase5-{$suffix}@example.invalid";
$phone = '+1512555' . str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
$cookieJar = dirname(__DIR__, 2) . "/.local/public-intake/phase5-import-{$suffix}.cookies";
$deniedCookieJar = dirname(__DIR__, 2) . "/.local/public-intake/phase5-denied-{$suffix}.cookies";
$createdPersonId = null;

try {
    $now = time();
    $baseClaims = [
        'v' => 1,
        'iss' => 'iskcon-public-intake-review',
        'aud' => 'iskcon-churchcrm-contact-import',
        'sub' => '1',
        'iat' => $now,
        'exp' => $now + 120,
        'jti' => bin2hex(random_bytes(16)),
        'submissionId' => '77777777-7777-4777-8777-' . str_pad(substr($suffix, 0, 8), 12, '7'),
        'approvedDecisionId' => '88888888-8888-4888-8888-' . str_pad(substr($suffix, 0, 8), 12, '8'),
        'submittedAt' => gmdate(DATE_ATOM),
        'contact' => [
            'firstName' => 'Phase',
            'lastName' => 'Five Test',
            'email' => $email,
            'mobilePhone' => $phone,
        ],
        'consent' => ['email' => 'confirmed', 'whatsApp' => 'declined'],
        'interests' => ['events', 'volunteering'],
    ];

    $deniedPreview = safeImportRequest(
        'http://localhost/plugins/iskcon-intake-review/import/preview',
        $deniedCookieJar,
        $nonNominatedApiKey,
        ['assertion' => safeImportAssertion($baseClaims, $reviewKey)]
    );
    safeImportAssert(
        $deniedPreview['status'] === 403 && str_contains($deniedPreview['body'], 'Import access denied'),
        'A non-nominated ChurchCRM user reached the approved-contact preview.'
    );

    $preview = safeImportRequest(
        'http://localhost/plugins/iskcon-intake-review/import/preview',
        $cookieJar,
        $apiKey,
        ['assertion' => safeImportAssertion($baseClaims, $reviewKey)]
    );
    safeImportAssert(
        $preview['status'] === 200 && str_contains($preview['body'], 'No matching person was found'),
        'A new fictional contact did not receive the create preview.'
    );
    $previewInputs = safeImportHiddenInputs($preview['body']);
    $confirm = safeImportRequest(
        'http://localhost/plugins/iskcon-intake-review/import/confirm',
        $cookieJar,
        $apiKey,
        [
            'csrf_token' => $previewInputs['csrf_token'] ?? '',
            'jti' => $previewInputs['jti'] ?? '',
            'action' => 'create',
        ]
    );
    safeImportAssert(
        $confirm['status'] === 200 && str_contains($confirm['body'], 'Contact saved'),
        'The confirmed fictional contact was not created (HTTP ' . $confirm['status'] . ': '
            . mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags($confirm['body'])) ?? ''), 0, 300) . ').'
    );
    $confirmInputs = safeImportHiddenInputs($confirm['body']);
    $createdReceipt = verifyContactImportReceiptAssertion(
        $confirmInputs['receipt'] ?? '',
        $reviewKey
    );
    safeImportAssert($createdReceipt['outcome'] === 'created', 'The create result did not return a created receipt.');
    $createdPersonId = $createdReceipt['personId'];

    $person = $pdo->prepare('SELECT per_ID, per_FirstName, per_LastName FROM person_per WHERE per_Email = :email');
    $person->execute(['email' => $email]);
    $created = $person->fetch(PDO::FETCH_ASSOC);
    safeImportAssert(
        is_array($created) && (int) $created['per_ID'] === $createdPersonId,
        'The created ChurchCRM person could not be reconciled by email.'
    );

    $customRow = $pdo->prepare('SELECT * FROM person_custom WHERE per_ID = :personId');
    $customRow->execute(['personId' => $createdPersonId]);
    $customValues = $customRow->fetch(PDO::FETCH_ASSOC);
    $customDefinitions = $pdo->query(
        "SELECT custom_Name, custom_Field FROM person_custom_master WHERE custom_Name IN "
        . "('Contact Source', 'Email Consent', 'WhatsApp Consent', 'Website Submission ID', "
        . "'Website Submitted At', 'Website Interests')"
    )->fetchAll(PDO::FETCH_KEY_PAIR);
    safeImportAssert(is_array($customValues), 'The created person has no custom-field row.');
    safeImportAssert(
        ($customValues[$customDefinitions['Contact Source']] ?? '') === 'Website'
        && ($customValues[$customDefinitions['Email Consent']] ?? '') === 'Confirmed'
        && ($customValues[$customDefinitions['WhatsApp Consent']] ?? '') === 'Declined'
        && ($customValues[$customDefinitions['Website Submission ID']] ?? '') === $baseClaims['submissionId'],
        'The created person did not preserve website provenance and consent.'
    );

    $linkClaims = $baseClaims;
    $linkClaims['iat'] = time();
    $linkClaims['exp'] = time() + 120;
    $linkClaims['jti'] = bin2hex(random_bytes(16));
    $linkClaims['submissionId'] = '99999999-9999-4999-8999-' . str_pad(substr($suffix, 0, 8), 12, '9');
    $linkClaims['approvedDecisionId'] = 'aaaaaaaa-aaaa-4aaa-8aaa-' . str_pad(substr($suffix, 0, 8), 12, 'a');
    $linkPreview = safeImportRequest(
        'http://localhost/plugins/iskcon-intake-review/import/preview',
        $cookieJar,
        $apiKey,
        ['assertion' => safeImportAssertion($linkClaims, $reviewKey)]
    );
    safeImportAssert(
        $linkPreview['status'] === 200 && str_contains($linkPreview['body'], 'An existing person matches'),
        'The second fictional submission did not receive the existing-person preview.'
    );
    $linkInputs = safeImportHiddenInputs($linkPreview['body']);
    $linkConfirm = safeImportRequest(
        'http://localhost/plugins/iskcon-intake-review/import/confirm',
        $cookieJar,
        $apiKey,
        [
            'csrf_token' => $linkInputs['csrf_token'] ?? '',
            'jti' => $linkInputs['jti'] ?? '',
            'action' => 'link_existing',
            'personId' => $linkInputs['personId'] ?? '',
        ]
    );
    $linkReceiptInputs = safeImportHiddenInputs($linkConfirm['body']);
    $linkReceipt = verifyContactImportReceiptAssertion($linkReceiptInputs['receipt'] ?? '', $reviewKey);
    safeImportAssert(
        $linkConfirm['status'] === 200
        && $linkReceipt['outcome'] === 'linked_existing'
        && $linkReceipt['personId'] === $createdPersonId,
        'The existing person was not linked without creating a second person.'
    );
    $personCount = $pdo->prepare('SELECT COUNT(*) FROM person_per WHERE per_Email = :email');
    $personCount->execute(['email' => $email]);
    safeImportAssert((int) $personCount->fetchColumn() === 1, 'The link flow created a duplicate ChurchCRM person.');

    $replay = safeImportRequest(
        'http://localhost/plugins/iskcon-intake-review/import/confirm',
        $cookieJar,
        $apiKey,
        [
            'csrf_token' => $linkInputs['csrf_token'] ?? '',
            'jti' => $linkInputs['jti'] ?? '',
            'action' => 'link_existing',
            'personId' => $createdPersonId,
        ]
    );
    safeImportAssert($replay['status'] === 409, 'A replayed import confirmation was accepted.');

    echo "ISKCON safe contact import integration test passed.\n";
} finally {
    if (!is_int($createdPersonId)) {
        $findCreated = $pdo->prepare('SELECT per_ID FROM person_per WHERE per_Email = :email LIMIT 1');
        $findCreated->execute(['email' => $email]);
        $foundPersonId = $findCreated->fetchColumn();
        if ($foundPersonId !== false) {
            $createdPersonId = (int) $foundPersonId;
        }
    }
    if (is_int($createdPersonId) && $createdPersonId > 0) {
        $deleteNote = $pdo->prepare('DELETE FROM note_nte WHERE nte_per_ID = :personId');
        $deleteNote->execute(['personId' => $createdPersonId]);
        $deleteCustom = $pdo->prepare('DELETE FROM person_custom WHERE per_ID = :personId');
        $deleteCustom->execute(['personId' => $createdPersonId]);
        $deletePerson = $pdo->prepare('DELETE FROM person_per WHERE per_ID = :personId');
        $deletePerson->execute(['personId' => $createdPersonId]);
    }
    foreach ([$cookieJar, $deniedCookieJar] as $cookieFile) {
        if (is_file($cookieFile)) {
            unlink($cookieFile);
        }
    }
}
