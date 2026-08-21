#!/usr/bin/env php
<?php

declare(strict_types=1);

if (getenv('IS_DDEV_PROJECT') !== 'true') {
    fwrite(STDERR, "This integration test only runs inside DDEV.\n");
    exit(1);
}

/**
 * @return array{status: int, headers: array<string, string>, body: string}
 */
function reviewHttpRequest(
    string $url,
    string $cookieJar,
    ?string $apiKey = null,
    ?array $postFields = null
): array {
    $curl = curl_init($url);
    if ($curl === false) {
        throw new RuntimeException('Unable to initialize the review integration request.');
    }

    $headers = [];
    if ($apiKey !== null) {
        $headers[] = 'X-API-Key: ' . $apiKey;
    }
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

    $response = curl_exec($curl);
    if ($response === false) {
        $error = curl_error($curl);
        curl_close($curl);
        throw new RuntimeException('Review integration request failed: ' . $error);
    }
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $headerSize = (int) curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    curl_close($curl);

    $rawHeaders = substr((string) $response, 0, $headerSize);
    $body = substr((string) $response, $headerSize);
    $parsedHeaders = [];
    foreach (preg_split('/\r?\n/', trim($rawHeaders)) ?: [] as $headerLine) {
        if (!str_contains($headerLine, ':')) {
            continue;
        }
        [$name, $value] = explode(':', $headerLine, 2);
        $parsedHeaders[strtolower(trim($name))] = trim($value);
    }

    return ['status' => $status, 'headers' => $parsedHeaders, 'body' => $body];
}

function reviewIntegrationAssert(bool $condition, string $message): void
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
if (!is_string($apiKey) || $apiKey === '') {
    throw new RuntimeException('The nominated DDEV reviewer API key is unavailable.');
}
$nonNominatedApiKey = $pdo->query(
    "SELECT usr_apiKey FROM user_usr WHERE usr_per_ID <> 1 "
    . "AND COALESCE(usr_apiKey, '') <> '' AND usr_EditSelf = 0 LIMIT 1"
)->fetchColumn();
if (!is_string($nonNominatedApiKey) || $nonNominatedApiKey === '') {
    throw new RuntimeException('A non-nominated DDEV user is unavailable for the access-control test.');
}

$temporaryDirectory = dirname(__DIR__, 2) . '/.local/public-intake/review-integration-test';
if (!is_dir($temporaryDirectory) && !mkdir($temporaryDirectory, 0700, true) && !is_dir($temporaryDirectory)) {
    throw new RuntimeException('Unable to create the review integration-test directory.');
}
$cookieJar = $temporaryDirectory . '/review-cookies.txt';
$replayCookieJar = $temporaryDirectory . '/replay-cookies.txt';
$anonymousCookieJar = $temporaryDirectory . '/anonymous-cookies.txt';
$deniedCookieJar = $temporaryDirectory . '/denied-cookies.txt';

try {
    $launch = reviewHttpRequest(
        'http://localhost/plugins/iskcon-intake-review/launch',
        $cookieJar,
        $apiKey
    );
    reviewIntegrationAssert($launch['status'] === 200, 'The nominated ChurchCRM reviewer launch failed.');
    reviewIntegrationAssert(
        str_contains(strtolower($launch['headers']['cache-control'] ?? ''), 'no-store'),
        'The reviewer launch response may be cached.'
    );

    $deniedLaunch = reviewHttpRequest(
        'http://localhost/plugins/iskcon-intake-review/launch',
        $deniedCookieJar,
        $nonNominatedApiKey
    );
    reviewIntegrationAssert(
        $deniedLaunch['status'] === 403
        && str_contains($deniedLaunch['body'], 'has not been nominated'),
        'A non-nominated ChurchCRM user was not denied as expected (HTTP '
        . $deniedLaunch['status'] . ': '
        . mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags($deniedLaunch['body'])) ?? ''), 0, 160)
        . ').'
    );

    $document = new DOMDocument();
    $previousErrors = libxml_use_internal_errors(true);
    $loaded = $document->loadHTML($launch['body']);
    libxml_clear_errors();
    libxml_use_internal_errors($previousErrors);
    reviewIntegrationAssert($loaded, 'The reviewer launch did not return valid HTML.');
    $form = $document->getElementById('review-launch');
    reviewIntegrationAssert($form instanceof DOMElement, 'The reviewer launch form is missing.');
    $assertionInputs = $document->getElementsByTagName('input');
    $assertion = '';
    foreach ($assertionInputs as $input) {
        if ($input instanceof DOMElement && $input->getAttribute('name') === 'assertion') {
            $assertion = $input->getAttribute('value');
            break;
        }
    }
    reviewIntegrationAssert(substr_count($assertion, '.') === 1, 'The signed review assertion is missing.');

    $signOn = reviewHttpRequest(
        'http://127.0.0.1:8081/admin/sso',
        $cookieJar,
        null,
        ['assertion' => $assertion]
    );
    reviewIntegrationAssert($signOn['status'] === 303, 'The signed review handoff was not accepted.');
    reviewIntegrationAssert(
        ($signOn['headers']['location'] ?? '') === '/admin/review',
        'The signed review handoff did not target the dashboard.'
    );

    $dashboard = reviewHttpRequest('http://127.0.0.1:8081/admin/review', $cookieJar);
    reviewIntegrationAssert($dashboard['status'] === 200, 'The authorized review dashboard did not open.');
    reviewIntegrationAssert(
        str_contains($dashboard['body'], 'Contact intake')
        && str_contains($dashboard['body'], 'Pending review')
        && (
            str_contains($dashboard['body'], 'Download approved website CSV')
            || str_contains($dashboard['body'], 'No approved website contacts to export')
        ),
        'The review dashboard is missing expected workflow controls.'
    );
    reviewIntegrationAssert(
        str_contains(strtolower($dashboard['headers']['cache-control'] ?? ''), 'no-store'),
        'The review dashboard response may be cached.'
    );

    $replay = reviewHttpRequest(
        'http://127.0.0.1:8081/admin/sso',
        $replayCookieJar,
        null,
        ['assertion' => $assertion]
    );
    reviewIntegrationAssert($replay['status'] === 403, 'A replayed review assertion was accepted.');

    $anonymous = reviewHttpRequest('http://127.0.0.1:8081/admin/review', $anonymousCookieJar);
    reviewIntegrationAssert($anonymous['status'] === 401, 'An anonymous browser opened the review dashboard.');

    echo "ISKCON review workflow integration test passed.\n";
} finally {
    foreach ([$cookieJar, $replayCookieJar, $anonymousCookieJar, $deniedCookieJar] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    if (is_dir($temporaryDirectory)) {
        rmdir($temporaryDirectory);
    }
}
