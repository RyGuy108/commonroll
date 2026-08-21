<?php

declare(strict_types=1);

use Iskcon\PublicIntake\FileRateLimiter;
use Iskcon\PublicIntake\ContactImportException;
use Iskcon\PublicIntake\JsonlContactImportReceiptStore;
use Iskcon\PublicIntake\JsonlReviewDecisionStore;
use Iskcon\PublicIntake\JsonlSubmissionStore;
use Iskcon\PublicIntake\JsonNonceStore;
use Iskcon\PublicIntake\ReviewAuthenticationException;
use Iskcon\PublicIntake\ReviewValidationException;
use Iskcon\PublicIntake\ValidationException;

use function Iskcon\PublicIntake\approvedIntakeExportRows;
use function Iskcon\PublicIntake\buildSubmission;
use function Iskcon\PublicIntake\createContactImportAssertion;
use function Iskcon\PublicIntake\reviewCounts;
use function Iskcon\PublicIntake\reviewStatusForSubmission;
use function Iskcon\PublicIntake\reviewWorkflowStatusForSubmission;
use function Iskcon\PublicIntake\verifyContactImportReceiptAssertion;
use function Iskcon\PublicIntake\verifyReviewAssertion;
use function Iskcon\Shared\readSecret;
use function Iskcon\WebsiteIntegration\approvedWebsiteSourcePage;
use function Iskcon\WebsiteIntegration\isWebsiteEmbedRequest;
use function Iskcon\WebsiteIntegration\normalizeWebsiteOrigins;
use function Iskcon\WebsiteIntegration\websiteFrameAncestorsPolicy;
use function Iskcon\WebsiteIntegration\withCurrentWebsiteOrigin;

require dirname(__DIR__) . '/src/Intake.php';
require dirname(__DIR__) . '/src/ContactMigration.php';
require dirname(__DIR__) . '/src/Review.php';
require dirname(__DIR__, 2) . '/shared/Secrets.php';
require dirname(__DIR__, 2) . '/shared/WebsiteIntegration.php';

$route = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
$staticFile = __DIR__ . $route;
if (PHP_SAPI === 'cli-server' && $route !== '/' && is_file($staticFile)) {
    return false;
}

$projectRoot = dirname(__DIR__, 3);
$environment = getenv('ISKCON_INTAKE_ENV') ?: 'development';
$isProduction = $environment === 'production';
$storagePath = getenv('ISKCON_INTAKE_STORAGE_PATH')
    ?: $projectRoot . '/.local/public-intake/submissions.jsonl';
$rateLimitPath = getenv('ISKCON_INTAKE_RATE_LIMIT_PATH')
    ?: $projectRoot . '/.local/public-intake/rate-limits.json';
$reviewDecisionPath = getenv('ISKCON_REVIEW_DECISIONS_PATH')
    ?: $projectRoot . '/.local/public-intake/review-decisions.jsonl';
$reviewNoncePath = getenv('ISKCON_REVIEW_NONCE_PATH')
    ?: $projectRoot . '/.local/public-intake/review-nonces.json';
$importReceiptPath = getenv('ISKCON_IMPORT_RECEIPTS_PATH')
    ?: $projectRoot . '/.local/public-intake/import-receipts.jsonl';
try {
    $hashKey = readSecret('ISKCON_INTAKE_HASH_KEY') ?: 'local-development-key-change-before-production';
    $reviewKey = readSecret('ISKCON_REVIEW_SSO_KEY');
} catch (RuntimeException $error) {
    error_log('Intake secret configuration rejected: ' . $error->getMessage());
    sendJson(503, [
        'status' => 'unavailable',
        'message' => 'The intake service is not configured.',
    ]);
}
$crmReviewUrl = trim((string) (getenv('ISKCON_REVIEW_CRM_URL')
    ?: 'https://iskcon-round-rock-crm.ddev.site/plugins/iskcon-intake-review/launch'));
$crmReviewScheme = strtolower((string) parse_url($crmReviewUrl, PHP_URL_SCHEME));
if (
    filter_var($crmReviewUrl, FILTER_VALIDATE_URL) === false
    || !in_array($crmReviewScheme, ['http', 'https'], true)
    || ($isProduction && $crmReviewScheme !== 'https')
) {
    $crmReviewUrl = '/';
}
$crmImportUrl = trim((string) (getenv('ISKCON_REVIEW_CRM_IMPORT_URL')
    ?: str_replace('/launch', '/import/preview', $crmReviewUrl)));
$crmImportScheme = strtolower((string) parse_url($crmImportUrl, PHP_URL_SCHEME));
$crmReviewOrigin = strtolower((string) parse_url($crmReviewUrl, PHP_URL_SCHEME)) . '://'
    . strtolower((string) parse_url($crmReviewUrl, PHP_URL_HOST)) . ':'
    . (string) (parse_url($crmReviewUrl, PHP_URL_PORT) ?: ($crmReviewScheme === 'https' ? 443 : 80));
$crmImportOrigin = $crmImportScheme . '://'
    . strtolower((string) parse_url($crmImportUrl, PHP_URL_HOST)) . ':'
    . (string) (parse_url($crmImportUrl, PHP_URL_PORT) ?: ($crmImportScheme === 'https' ? 443 : 80));
if (
    filter_var($crmImportUrl, FILTER_VALIDATE_URL) === false
    || !in_array($crmImportScheme, ['http', 'https'], true)
    || ($isProduction && $crmImportScheme !== 'https')
    || !hash_equals($crmReviewOrigin, $crmImportOrigin)
) {
    $crmImportUrl = '/';
}
$configuredWebsiteOrigins = normalizeWebsiteOrigins(
    getenv('ISKCON_INTAKE_ALLOWED_ORIGINS') ?: 'https://www.roundrockiskcon.com,https://roundrockiskcon.com',
    $isProduction
);
$publicServiceOrigins = normalizeWebsiteOrigins(
    (string) getenv('ISKCON_INTAKE_PUBLIC_ORIGIN'),
    $isProduction
);
$allowedOrigins = array_values(array_unique(array_merge($configuredWebsiteOrigins, $publicServiceOrigins)));
if (!$isProduction) {
    $allowedOrigins = withCurrentWebsiteOrigin($allowedOrigins, $_SERVER);
}
$embedOrigins = normalizeWebsiteOrigins(
    getenv('ISKCON_INTAKE_EMBED_ORIGINS') ?: implode(',', $configuredWebsiteOrigins),
    $isProduction
);
$isEmbedded = isWebsiteEmbedRequest($_GET);
$sourcePage = approvedWebsiteSourcePage(
    $_GET['source'] ?? '',
    $configuredWebsiteOrigins,
    'https://www.roundrockiskcon.com/'
);

header('X-Content-Type-Options: nosniff');
header_remove('X-Powered-By');
$isAdminRoute = str_starts_with($route, '/admin/');
header('Referrer-Policy: ' . ($isAdminRoute ? 'no-referrer' : 'strict-origin-when-cross-origin'));
header("Permissions-Policy: camera=(), microphone=(), geolocation=()");
$frameAncestors = !$isAdminRoute && $isEmbedded
    ? websiteFrameAncestorsPolicy($embedOrigins)
    : "'none'";
header("Content-Security-Policy: default-src 'self'; base-uri 'none'; object-src 'none'; style-src 'self'; img-src 'self' data:; form-action 'self'; frame-ancestors {$frameAncestors}");
if ($isProduction) {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

if ($isProduction && (strlen($hashKey) < 32 || strlen($reviewKey) < 32 || $publicServiceOrigins === [])) {
    sendJson(503, [
        'status' => 'unavailable',
        'message' => 'The intake service is not configured.',
    ]);
}

$origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
if (str_starts_with($route, '/api/') && $origin !== '') {
    if ($isProduction && !in_array($origin, $allowedOrigins, true)) {
        sendJson(403, ['status' => 'forbidden', 'message' => 'This website origin is not allowed.']);
    }
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
    header('Access-Control-Allow-Headers: Content-Type');
    header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method === 'OPTIONS' && str_starts_with($route, '/api/')) {
    http_response_code(204);
    exit;
}

if ($route === '/api/v1/health' && $method === 'GET') {
    sendJson(200, ['status' => 'ok', 'service' => 'iskcon-public-intake', 'schemaVersion' => 1]);
}

$isHttps = ($_SERVER['HTTPS'] ?? '') === 'on'
    || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
session_name('ISKCON_INTAKE_SESSION');
session_set_cookie_params([
    'httponly' => true,
    'secure' => $isHttps,
    'samesite' => 'Lax',
]);
session_start();

if ($route === '/admin/sso' && $method === 'POST') {
    try {
        $claims = verifyReviewAssertion((string) ($_POST['assertion'] ?? ''), $reviewKey);
        if (!(new JsonNonceStore($reviewNoncePath))->consume($claims['jti'], $claims['exp'])) {
            throw new ReviewAuthenticationException('The review assertion has already been used.');
        }

        session_regenerate_id(true);
        $_SESSION['review_user_id'] = (int) $claims['sub'];
        $_SESSION['review_expires_at'] = time() + 1800;
        $_SESSION['review_csrf'] = bin2hex(random_bytes(24));
        header('Location: /admin/review', true, 303);
        exit;
    } catch (ReviewAuthenticationException $error) {
        error_log('Review sign-on rejected: ' . $error->getMessage());
        renderReviewAccessMessage(
            403,
            'Review access was not accepted',
            'Return to ChurchCRM and open Contact intake again.',
            $crmReviewUrl
        );
    } catch (Throwable $error) {
        error_log('Review sign-on failure: ' . $error->getMessage());
        renderReviewAccessMessage(
            503,
            'Review access is temporarily unavailable',
            'Please try again later or contact the system administrator.',
            $crmReviewUrl
        );
    }
}

if ($route === '/admin/review' && $method === 'GET') {
    $reviewerId = requireReviewer($crmReviewUrl);
    try {
        $submissions = (new JsonlSubmissionStore($storagePath))->all();
        $latestDecisions = (new JsonlReviewDecisionStore($reviewDecisionPath))->latestBySubmissionId();
        $latestImports = (new JsonlContactImportReceiptStore($importReceiptPath))->latestBySubmissionId();
        renderReviewDashboard(
            $submissions,
            $latestDecisions,
            $latestImports,
            $reviewerId,
            (string) ($_SESSION['review_csrf'] ?? ''),
            $environment,
            $crmReviewUrl
        );
    } catch (Throwable $error) {
        error_log('Review dashboard failure: ' . $error->getMessage());
        renderReviewAccessMessage(
            500,
            'The review queue could not be opened',
            'No submissions or decisions were changed. Please try again later.',
            $crmReviewUrl
        );
    }
}

if ($route === '/admin/review/import' && $method === 'POST') {
    $reviewerId = requireReviewer($crmReviewUrl);
    requireReviewCsrf((string) ($_POST['_csrf'] ?? ''), $crmReviewUrl);
    try {
        $submissionId = strtolower(trim((string) ($_POST['submissionId'] ?? '')));
        $submissions = (new JsonlSubmissionStore($storagePath))->all();
        $submission = null;
        foreach ($submissions as $candidate) {
            if (strtolower((string) ($candidate['id'] ?? '')) === $submissionId) {
                $submission = $candidate;
                break;
            }
        }
        if ($submission === null) {
            throw new ContactImportException('The selected submission no longer exists.');
        }
        $latestDecisions = (new JsonlReviewDecisionStore($reviewDecisionPath))->latestBySubmissionId();
        $decision = is_array($latestDecisions[$submissionId] ?? null) ? $latestDecisions[$submissionId] : [];
        $latestImports = (new JsonlContactImportReceiptStore($importReceiptPath))->latestBySubmissionId();
        if (isset($latestImports[$submissionId])) {
            throw new ContactImportException('This submission is already linked to ChurchCRM.');
        }
        $assertion = createContactImportAssertion($submission, $decision, $reviewerId, $reviewKey);
        renderContactImportHandoff($crmImportUrl, $assertion);
    } catch (ContactImportException $error) {
        $_SESSION['review_flash_error'] = $error->getMessage();
        header('Location: /admin/review?status=approved', true, 303);
        exit;
    } catch (Throwable $error) {
        error_log('Approved contact import handoff failure: ' . $error->getMessage());
        $_SESSION['review_flash_error'] = 'The contact could not be sent to ChurchCRM. No contact was changed.';
        header('Location: /admin/review?status=approved', true, 303);
        exit;
    }
}

if ($route === '/admin/review/import-result' && $method === 'POST') {
    try {
        $claims = verifyContactImportReceiptAssertion((string) ($_POST['receipt'] ?? ''), $reviewKey);
        $submissions = (new JsonlSubmissionStore($storagePath))->all();
        $knownSubmissionIds = array_map(
            static fn (array $submission): string => strtolower((string) ($submission['id'] ?? '')),
            $submissions
        );
        if (!in_array($claims['submissionId'], $knownSubmissionIds, true)) {
            throw new ContactImportException('The imported contact intake record no longer exists.');
        }
        (new JsonlContactImportReceiptStore($importReceiptPath))->append($claims);

        $sessionReviewerId = filter_var($_SESSION['review_user_id'] ?? null, FILTER_VALIDATE_INT);
        $sessionExpiresAt = filter_var($_SESSION['review_expires_at'] ?? null, FILTER_VALIDATE_INT);
        if (
            is_int($sessionReviewerId)
            && $sessionReviewerId === (int) $claims['sub']
            && is_int($sessionExpiresAt)
            && $sessionExpiresAt >= time()
        ) {
            $_SESSION['review_flash'] = $claims['outcome'] === 'created'
                ? 'The approved contact was created in ChurchCRM.'
                : 'The approved intake record was linked to an existing ChurchCRM person.';
            header('Location: /admin/review?status=imported', true, 303);
            exit;
        }
        renderReviewAccessMessage(
            200,
            'ChurchCRM link recorded',
            'The import was saved. Open Contact intake from ChurchCRM to continue.',
            $crmReviewUrl
        );
    } catch (ContactImportException $error) {
        error_log('Contact import receipt rejected: ' . $error->getMessage());
        renderReviewAccessMessage(
            409,
            'ChurchCRM link could not be recorded',
            'Return to Contact intake and check whether this contact already appears as imported.',
            $crmReviewUrl
        );
    } catch (Throwable $error) {
        error_log('Contact import receipt failure: ' . $error->getMessage());
        renderReviewAccessMessage(
            500,
            'ChurchCRM link could not be recorded',
            'The CRM record may have been saved. Return to Contact intake and run the duplicate check before trying again.',
            $crmReviewUrl
        );
    }
}

if ($route === '/admin/review/decision' && $method === 'POST') {
    $reviewerId = requireReviewer($crmReviewUrl);
    requireReviewCsrf((string) ($_POST['_csrf'] ?? ''), $crmReviewUrl);

    try {
        $submissionId = strtolower(trim((string) ($_POST['submissionId'] ?? '')));
        $submissions = (new JsonlSubmissionStore($storagePath))->all();
        $knownSubmissionIds = array_map(
            static fn (array $submission): string => strtolower((string) ($submission['id'] ?? '')),
            $submissions
        );
        if (!in_array($submissionId, $knownSubmissionIds, true)) {
            throw new ReviewValidationException('The selected submission no longer exists.');
        }

        (new JsonlReviewDecisionStore($reviewDecisionPath))->append(
            $submissionId,
            (string) ($_POST['decision'] ?? ''),
            (string) ($_POST['note'] ?? ''),
            $reviewerId
        );
        $_SESSION['review_flash'] = 'The review decision was saved.';
        $returnFilter = normalizeReviewFilter((string) ($_POST['returnFilter'] ?? 'pending'));
        header('Location: /admin/review?status=' . rawurlencode($returnFilter), true, 303);
        exit;
    } catch (ReviewValidationException $error) {
        $_SESSION['review_flash_error'] = $error->getMessage();
        header('Location: /admin/review', true, 303);
        exit;
    } catch (Throwable $error) {
        error_log('Review decision failure: ' . $error->getMessage());
        $_SESSION['review_flash_error'] = 'The decision could not be saved. No queue data was changed.';
        header('Location: /admin/review', true, 303);
        exit;
    }
}

if ($route === '/admin/review/export.csv' && $method === 'GET') {
    requireReviewer($crmReviewUrl);
    try {
        $submissions = (new JsonlSubmissionStore($storagePath))->all();
        $latestDecisions = (new JsonlReviewDecisionStore($reviewDecisionPath))->latestBySubmissionId();
        $latestImports = (new JsonlContactImportReceiptStore($importReceiptPath))->latestBySubmissionId();
        downloadApprovedReviewCsv(approvedIntakeExportRows($submissions, $latestDecisions, $latestImports));
    } catch (Throwable $error) {
        error_log('Approved review export failure: ' . $error->getMessage());
        renderReviewAccessMessage(
            500,
            'The approved export could not be created',
            'No submissions or decisions were changed. Please try again later.',
            $crmReviewUrl
        );
    }
}

if ($route === '/admin/logout' && $method === 'POST') {
    requireReviewer($crmReviewUrl);
    requireReviewCsrf((string) ($_POST['_csrf'] ?? ''), $crmReviewUrl);
    unset(
        $_SESSION['review_user_id'],
        $_SESSION['review_expires_at'],
        $_SESSION['review_csrf'],
        $_SESSION['review_flash'],
        $_SESSION['review_flash_error']
    );
    session_regenerate_id(true);
    renderReviewAccessMessage(
        200,
        'Signed out of contact-intake review',
        'Your ChurchCRM login is unchanged.',
        $crmReviewUrl
    );
}

if (($route === '/' || $route === '/join') && $method === 'GET') {
    $_SESSION['intake_csrf'] = bin2hex(random_bytes(24));
    renderForm([], [], (string) $_SESSION['intake_csrf'], $environment, $isEmbedded, $sourcePage);
}

if ($route === '/api/v1/submissions' && $method === 'POST') {
    $contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($contentLength > 32_768) {
        sendJson(413, ['status' => 'invalid', 'message' => 'The submission is too large.']);
    }

    $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
    $isJson = str_contains($contentType, 'application/json');
    $input = $isJson ? decodeJsonBody() : $_POST;
    $sourcePage = approvedWebsiteSourcePage(
        $input['sourcePage'] ?? $sourcePage,
        $configuredWebsiteOrigins,
        'https://www.roundrockiskcon.com/'
    );
    $wantsJson = $isJson || str_contains(strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json');

    if (!$isJson) {
        $csrf = (string) ($input['_csrf'] ?? '');
        $expectedCsrf = (string) ($_SESSION['intake_csrf'] ?? '');
        if ($expectedCsrf === '' || !hash_equals($expectedCsrf, $csrf)) {
            respondToSubmissionError(
                403,
                ['form' => 'Your form session expired. Refresh the page and try again.'],
                $input,
                $wantsJson,
                $environment,
                $isEmbedded,
                $sourcePage
            );
        }
    } elseif ($isProduction && $origin === '') {
        sendJson(403, ['status' => 'forbidden', 'message' => 'A permitted website origin is required.']);
    }

    // A filled honeypot receives a generic success response but is not persisted.
    if (trim((string) ($input['website'] ?? '')) !== '') {
        respondToSubmissionSuccess('accepted', $wantsJson, $isEmbedded);
    }

    $rateLimiter = new FileRateLimiter($rateLimitPath, $hashKey);
    $clientIdentity = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    if (!$rateLimiter->allow($clientIdentity, 5, 3600)) {
        respondToSubmissionError(
            429,
            ['form' => 'Too many submissions were received. Please try again later.'],
            $input,
            $wantsJson,
            $environment,
            $isEmbedded,
            $sourcePage
        );
    }

    try {
        $submission = buildSubmission($input, $hashKey);
        $stored = (new JsonlSubmissionStore($storagePath))->append($submission);
        unset($_SESSION['intake_csrf']);
        respondToSubmissionSuccess((string) $stored['id'], $wantsJson, $isEmbedded);
    } catch (ValidationException $error) {
        respondToSubmissionError(422, $error->errors(), $input, $wantsJson, $environment, $isEmbedded, $sourcePage);
    } catch (Throwable $error) {
        error_log('Public intake failure: ' . $error->getMessage());
        respondToSubmissionError(
            500,
            ['form' => 'We could not save your information. Please try again later.'],
            $input,
            $wantsJson,
            $environment,
            $isEmbedded,
            $sourcePage
        );
    }
}

if (str_starts_with($route, '/api/')) {
    sendJson(404, ['status' => 'not_found', 'message' => 'Endpoint not found.']);
}

http_response_code(404);
header('Content-Type: text/html; charset=utf-8');
echo '<!doctype html><title>Page not found</title><h1>Page not found</h1>';

function normalizeReviewFilter(string $filter): string
{
    return in_array($filter, ['pending', 'approved', 'hold', 'imported', 'all'], true) ? $filter : 'pending';
}

function requireReviewer(string $crmReviewUrl): int
{
    $reviewerId = filter_var($_SESSION['review_user_id'] ?? null, FILTER_VALIDATE_INT);
    $expiresAt = filter_var($_SESSION['review_expires_at'] ?? null, FILTER_VALIDATE_INT);
    if (!is_int($reviewerId) || $reviewerId < 1 || !is_int($expiresAt) || $expiresAt < time()) {
        unset(
            $_SESSION['review_user_id'],
            $_SESSION['review_expires_at'],
            $_SESSION['review_csrf'],
            $_SESSION['review_flash'],
            $_SESSION['review_flash_error']
        );
        renderReviewAccessMessage(
            401,
            'ChurchCRM sign-in required',
            'Open Contact intake from ChurchCRM to verify your nominated access.',
            $crmReviewUrl
        );
    }

    return $reviewerId;
}

function requireReviewCsrf(string $providedToken, string $crmReviewUrl): void
{
    $expectedToken = (string) ($_SESSION['review_csrf'] ?? '');
    if ($expectedToken === '' || !hash_equals($expectedToken, $providedToken)) {
        renderReviewAccessMessage(
            403,
            'The review form expired',
            'Return to the review dashboard and try again.',
            $crmReviewUrl
        );
    }
}

/** @return never */
function renderContactImportHandoff(string $endpoint, string $assertion): never
{
    $scheme = strtolower((string) parse_url($endpoint, PHP_URL_SCHEME));
    $host = (string) parse_url($endpoint, PHP_URL_HOST);
    if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
        throw new ContactImportException('The ChurchCRM import address is unavailable.');
    }
    $origin = $scheme . '://' . $host;
    $port = parse_url($endpoint, PHP_URL_PORT);
    if (is_int($port)) {
        $origin .= ':' . $port;
    }
    $nonce = base64_encode(random_bytes(18));
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    header(
        "Content-Security-Policy: default-src 'none'; base-uri 'none'; form-action {$origin}; "
        . "script-src 'nonce-{$nonce}'; frame-ancestors 'none'"
    );
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">';
    echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<title>Checking ChurchCRM</title></head><body><main>';
    echo '<h1>Checking ChurchCRM</h1><p>The approved contact is being checked for an existing person.</p>';
    echo '<form id="contact-import" method="post" action="' . h($endpoint) . '">';
    echo '<input type="hidden" name="assertion" value="' . h($assertion) . '">';
    echo '<button type="submit">Continue to duplicate check</button></form>';
    echo '<script nonce="' . h($nonce) . '">document.getElementById("contact-import").submit();</script>';
    echo '</main></body></html>';
    exit;
}

/** @return never */
function renderReviewAccessMessage(
    int $status,
    string $title,
    string $message,
    string $crmReviewUrl
): never {
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">';
    echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<title>' . h($title) . ' | ISKCON of Round Rock</title>';
    echo '<link rel="stylesheet" href="/assets/review.css"></head><body>';
    echo '<main class="review-shell review-shell--message"><section class="review-card message-panel">';
    echo '<div class="review-eyebrow">ISKCON of Round Rock</div><h1>' . h($title) . '</h1>';
    echo '<p>' . h($message) . '</p><a class="primary-link" href="' . h($crmReviewUrl) . '">Return to ChurchCRM</a>';
    echo '</section></main></body></html>';
    exit;
}

/**
 * @param array<int, array<string, string>> $rows
 * @return never
 */
function downloadApprovedReviewCsv(array $rows): never
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="approved-website-signups-' . gmdate('Y-m-d') . '.csv"');
    header('Cache-Control: no-store');

    $output = fopen('php://output', 'wb');
    if ($output === false) {
        throw new RuntimeException('Unable to create the approved CSV export.');
    }
    fputcsv($output, \Iskcon\PublicIntake\REVIEW_EXPORT_HEADERS, ',', '"', '');
    foreach ($rows as $row) {
        fputcsv($output, array_map(
            static fn (string $header): string => $row[$header] ?? '',
            \Iskcon\PublicIntake\REVIEW_EXPORT_HEADERS
        ), ',', '"', '');
    }
    fclose($output);
    exit;
}

/**
 * @param array<int, array<string, mixed>> $submissions
 * @param array<string, array<string, mixed>> $latestDecisions
 * @param array<string, array<string, mixed>> $latestImports
 * @return never
 */
function renderReviewDashboard(
    array $submissions,
    array $latestDecisions,
    array $latestImports,
    int $reviewerId,
    string $csrf,
    string $environment,
    string $crmReviewUrl
): never {
    $crmOrigin = (string) parse_url($crmReviewUrl, PHP_URL_SCHEME) . '://'
        . (string) parse_url($crmReviewUrl, PHP_URL_HOST);
    $crmPort = parse_url($crmReviewUrl, PHP_URL_PORT);
    if (is_int($crmPort)) {
        $crmOrigin .= ':' . $crmPort;
    }
    usort(
        $submissions,
        static fn (array $left, array $right): int => strcmp(
            (string) ($right['submittedAt'] ?? ''),
            (string) ($left['submittedAt'] ?? '')
        )
    );
    $filter = normalizeReviewFilter((string) ($_GET['status'] ?? 'pending'));
    $counts = reviewCounts($submissions, $latestDecisions, $latestImports);
    $approvedWebsiteCount = count(approvedIntakeExportRows($submissions, $latestDecisions, $latestImports));
    $visible = array_values(array_filter(
        $submissions,
        static fn (array $submission): bool => $filter === 'all'
            || reviewWorkflowStatusForSubmission($submission, $latestDecisions, $latestImports) === $filter
    ));
    $flash = (string) ($_SESSION['review_flash'] ?? '');
    $flashError = (string) ($_SESSION['review_flash_error'] ?? '');
    unset($_SESSION['review_flash'], $_SESSION['review_flash_error']);

    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">';
    echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<title>Contact intake | ISKCON of Round Rock</title>';
    echo '<link rel="stylesheet" href="/assets/review.css"></head><body>';
    echo '<main class="review-shell"><header class="review-header"><div>';
    echo '<div class="review-eyebrow">ISKCON of Round Rock · Private staff area</div>';
    echo '<h1>Contact intake</h1><p>Review website signups and prepared migration contacts, check for duplicates, and deliberately link approved contacts to ChurchCRM.</p></div>';
    echo '<div class="header-actions"><a href="' . h($crmReviewUrl) . '">ChurchCRM</a>';
    echo '<form method="post" action="/admin/logout"><input type="hidden" name="_csrf" value="' . h($csrf) . '">';
    echo '<button class="quiet-button" type="submit">Sign out of review</button></form></div></header>';

    if ($environment !== 'production') {
        echo '<div class="review-notice"><strong>Local demonstration:</strong> use fictional contact information only.</div>';
    }
    if ($flash !== '') {
        echo '<div class="flash flash--success" role="status">' . h($flash) . '</div>';
    }
    if ($flashError !== '') {
        echo '<div class="flash flash--error" role="alert">' . h($flashError) . '</div>';
    }

    echo '<nav class="status-grid" aria-label="Review status">';
    foreach ([
        'pending' => ['Pending review', $counts['pending']],
        'approved' => ['Approved', $counts['approved']],
        'hold' => ['On hold', $counts['hold']],
        'imported' => ['Imported', $counts['imported']],
        'all' => ['All submissions', $counts['total']],
    ] as $status => [$label, $count]) {
        $active = $filter === $status ? ' status-card--active' : '';
        echo '<a class="status-card' . $active . '" href="/admin/review?status=' . h($status) . '">';
        echo '<span>' . h($label) . '</span><strong>' . h((string) $count) . '</strong></a>';
    }
    echo '</nav>';

    echo '<section class="review-toolbar"><div><h2>' . h(ucfirst($filter === 'all' ? 'all submissions' : $filter)) . '</h2>';
    echo '<p>' . h((string) count($visible)) . ' shown · Reviewer account #' . h((string) $reviewerId) . '</p></div>';
    if ($approvedWebsiteCount > 0) {
        echo '<a class="primary-link" href="/admin/review/export.csv">Download approved website CSV</a>';
    } else {
        echo '<span class="disabled-link" aria-disabled="true">No approved website contacts to export</span>';
    }
    echo '</section>';

    if ($visible === []) {
        echo '<section class="review-card empty-state"><h2>Nothing here yet</h2>';
        echo '<p>Submissions in this status will appear here.</p></section>';
    }

    echo '<section class="submission-list">';
    foreach ($visible as $submission) {
        $id = strtolower((string) ($submission['id'] ?? ''));
        $decisionStatus = reviewStatusForSubmission($submission, $latestDecisions);
        $status = reviewWorkflowStatusForSubmission($submission, $latestDecisions, $latestImports);
        $decision = is_array($latestDecisions[$id] ?? null) ? $latestDecisions[$id] : [];
        $importReceipt = is_array($latestImports[$id] ?? null) ? $latestImports[$id] : [];
        $contact = is_array($submission['contact'] ?? null) ? $submission['contact'] : [];
        $consent = is_array($submission['consent'] ?? null) ? $submission['consent'] : [];
        $interests = is_array($submission['interests'] ?? null) ? $submission['interests'] : [];
        $flags = is_array($submission['reviewFlags'] ?? null) ? $submission['reviewFlags'] : [];
        $metadata = is_array($submission['metadata'] ?? null) ? $submission['metadata'] : [];
        $isMigration = ($submission['source'] ?? '') === 'contact_migration';
        $sourceLabel = $isMigration ? 'Prepared migration contact' : 'Website signup';
        $fullName = trim((string) ($contact['firstName'] ?? '') . ' ' . (string) ($contact['lastName'] ?? ''));

        echo '<article class="review-card submission-card"><header class="submission-heading"><div>';
        echo '<div class="status-badge status-badge--' . h($status) . '">' . h($status === 'hold' ? 'On hold' : ucfirst($status)) . '</div>';
        echo '<h2>' . h($fullName === '' ? 'Unnamed submission' : $fullName) . '</h2>';
        echo '<p>' . h($sourceLabel) . ' · ' . h($isMigration ? 'Prepared ' : 'Received ')
            . h(formatReviewDate((string) ($submission['submittedAt'] ?? ''))) . '</p></div>';
        echo '<code title="Submission ID">' . h(substr($id, 0, 8)) . '</code></header>';

        if ($flags !== []) {
            $flagLabels = array_map(
                static fn (mixed $flag): string => ucfirst(str_replace('_', ' ', preg_replace(
                    '/^migration_/',
                    '',
                    (string) $flag
                ) ?? (string) $flag)),
                $flags
            );
            echo '<div class="flag" role="note"><strong>Review flag:</strong> ' . h(implode(', ', $flagLabels));
            if (!empty($submission['possibleDuplicateOf'])) {
                echo ' of ' . h(substr((string) $submission['possibleDuplicateOf'], 0, 8));
            }
            echo '</div>';
        }

        echo '<dl class="contact-grid"><div><dt>Email</dt><dd>' . h(($contact['email'] ?? '') ?: 'Not provided') . '</dd></div>';
        echo '<div><dt>Mobile / WhatsApp</dt><dd>' . h(($contact['mobilePhone'] ?? '') ?: 'Not provided') . '</dd></div>';
        echo '<div><dt>Email updates</dt><dd>' . h(ucfirst((string) ($consent['email'] ?? 'unknown'))) . '</dd></div>';
        echo '<div><dt>WhatsApp updates</dt><dd>' . h(ucfirst((string) ($consent['whatsApp'] ?? 'unknown'))) . '</dd></div></dl>';

        echo '<div class="submission-detail"><strong>Interests</strong><p>';
        echo h($interests === [] ? 'None selected' : implode(', ', $interests)) . '</p></div>';
        if ($isMigration) {
            $contactSources = is_array($metadata['contactSources'] ?? null) ? $metadata['contactSources'] : [];
            $sourceRows = is_array($metadata['sourceRows'] ?? null) ? $metadata['sourceRows'] : [];
            echo '<div class="submission-detail"><strong>Migration provenance</strong><p>';
            echo h($contactSources === [] ? 'Source unavailable' : implode(', ', $contactSources));
            if ($sourceRows !== []) {
                echo ' · ' . h(implode(', ', $sourceRows));
            }
            echo '</p></div>';
        }
        if (trim((string) ($submission['notes'] ?? '')) !== '') {
            echo '<div class="submission-detail"><strong>Visitor note</strong><p>' . h($submission['notes']) . '</p></div>';
        }
        if ($decision !== []) {
            echo '<div class="decision-history"><strong>Latest decision</strong><p>';
            echo h(ucfirst((string) ($decision['decision'] ?? ''))) . ' by reviewer #';
            echo h((string) ($decision['reviewerId'] ?? '')) . ' on ';
            echo h(formatReviewDate((string) ($decision['reviewedAt'] ?? '')));
            if (trim((string) ($decision['note'] ?? '')) !== '') {
                echo ' · ' . h($decision['note']);
            }
            echo '</p></div>';
        }

        if ($importReceipt !== []) {
            $outcomeLabel = ($importReceipt['outcome'] ?? '') === 'created'
                ? 'Created ChurchCRM person'
                : 'Linked to existing ChurchCRM person';
            echo '<div class="import-history"><strong>ChurchCRM link</strong><p>';
            echo h($outcomeLabel) . ' <a href="' . h($crmOrigin . '/v2/user/' . (string) ($importReceipt['personId'] ?? '')) . '">#';
            echo h((string) ($importReceipt['personId'] ?? '')) . '</a> on ';
            echo h(formatReviewDate((string) ($importReceipt['importedAt'] ?? '')));
            if ($decisionStatus === 'hold') {
                echo ' · <strong>This person is already in ChurchCRM even though the submission is now on hold.</strong>';
            }
            echo '</p></div>';
        }

        if ($status === 'approved') {
            echo '<form class="import-form" method="post" action="/admin/review/import">';
            echo '<input type="hidden" name="_csrf" value="' . h($csrf) . '">';
            echo '<input type="hidden" name="submissionId" value="' . h($id) . '">';
            echo '<button class="import-button" type="submit">Check duplicates &amp; import into ChurchCRM</button>';
            echo '<p>This opens a final preview. Existing people are never overwritten.</p></form>';
        }

        echo '<form class="decision-form" method="post" action="/admin/review/decision">';
        echo '<input type="hidden" name="_csrf" value="' . h($csrf) . '">';
        echo '<input type="hidden" name="submissionId" value="' . h($id) . '">';
        echo '<input type="hidden" name="returnFilter" value="' . h($filter) . '">';
        echo '<label>Coordinator note (optional)<textarea name="note" maxlength="500" rows="2" placeholder="Reason for a hold or duplicate decision"></textarea></label>';
        echo '<div class="decision-actions"><button class="approve-button" type="submit" name="decision" value="approved">Approve for import</button>';
        echo '<button class="hold-button" type="submit" name="decision" value="hold">Place on hold</button></div></form>';
        echo '</article>';
    }
    echo '</section></main></body></html>';
    exit;
}

function formatReviewDate(string $value): string
{
    try {
        return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('America/Chicago'))->format('M j, Y g:i a T');
    } catch (Throwable) {
        return 'Unknown date';
    }
}

/** @return array<string, mixed> */
function decodeJsonBody(): array
{
    try {
        $decoded = json_decode((string) file_get_contents('php://input'), true, 64, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        sendJson(400, ['status' => 'invalid', 'message' => 'The JSON body is invalid.']);
    }

    if (!is_array($decoded)) {
        sendJson(400, ['status' => 'invalid', 'message' => 'The JSON body must be an object.']);
    }

    return $decoded;
}

/** @param array<string, mixed> $payload
 *  @return never
 */
function sendJson(int $status, array $payload): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    exit;
}

/** @return never */
function respondToSubmissionSuccess(string $submissionId, bool $wantsJson, bool $isEmbedded): never
{
    if ($wantsJson) {
        sendJson(202, [
            'status' => 'accepted',
            'submissionId' => $submissionId,
            'message' => 'Your information was received for review.',
        ]);
    }

    $bodyClass = $isEmbedded ? ' class="is-embedded"' : '';
    $repeatUrl = $isEmbedded ? '/?embed=wix' : '/';
    http_response_code(202);
    header('Content-Type: text/html; charset=utf-8');
    echo <<<HTML
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Thank you | ISKCON of Round Rock</title>
  <link rel="stylesheet" href="/assets/intake.css">
</head>
<body{$bodyClass}>
  <main class="shell shell--message">
    <section class="card message-card">
      <div class="eyebrow">ISKCON of Round Rock</div>
      <h1>Thank you</h1>
      <p>Your information was received and will be reviewed by an authorized temple coordinator.</p>
      <a class="button" href="{$repeatUrl}">Submit another response</a>
    </section>
  </main>
</body>
</html>
HTML;
    exit;
}

/**
 * @param array<string, string> $errors
 * @param array<string, mixed> $input
 * @return never
 */
function respondToSubmissionError(
    int $status,
    array $errors,
    array $input,
    bool $wantsJson,
    string $environment,
    bool $isEmbedded,
    string $sourcePage
): never {
    if ($wantsJson) {
        sendJson($status, ['status' => 'invalid', 'errors' => $errors]);
    }

    http_response_code($status);
    $_SESSION['intake_csrf'] = bin2hex(random_bytes(24));
    renderForm($input, $errors, (string) $_SESSION['intake_csrf'], $environment, $isEmbedded, $sourcePage);
}

function h(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** @param array<string, mixed> $values */
function isChecked(array $values, string $field, ?string $choice = null): string
{
    $value = $values[$field] ?? null;
    $checked = $choice === null
        ? in_array(strtolower((string) $value), ['1', 'true', 'yes', 'on'], true)
        : in_array($choice, is_array($value) ? $value : [$value], true);

    return $checked ? ' checked' : '';
}

/**
 * @param array<string, mixed> $values
 * @param array<string, string> $errors
 * @return never
 */
function renderForm(
    array $values,
    array $errors,
    string $csrf,
    string $environment,
    bool $isEmbedded = false,
    string $sourcePage = 'https://www.roundrockiskcon.com/'
): never
{
    $fieldError = static fn (string $field): string => isset($errors[$field])
        ? '<p class="field-error" id="error-' . h($field) . '">' . h($errors[$field]) . '</p>'
        : '';
    $errorClass = static fn (string $field): string => isset($errors[$field]) ? ' input--error' : '';
    $describedBy = static fn (string $field): string => isset($errors[$field])
        ? ' aria-describedby="error-' . h($field) . '"'
        : '';
    $developmentNotice = $environment !== 'production'
        ? '<div class="dev-notice"><strong>Local demonstration:</strong> use fictional contact information only.</div>'
        : '';

    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="en"><head>';
    echo '<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<title>Stay connected | ISKCON of Round Rock</title>';
    echo '<meta name="description" content="Share your contact preferences with ISKCON of Round Rock.">';
    echo '<link rel="stylesheet" href="/assets/intake.css"></head><body' . ($isEmbedded ? ' class="is-embedded"' : '') . '>';
    echo '<main class="shell"><header class="intro"><div class="eyebrow">ISKCON of Round Rock</div>';
    echo '<h1>Stay connected</h1><p>Tell us how you would like to hear about temple programs, classes, and seva opportunities.</p></header>';
    echo $developmentNotice;
    echo '<form class="card" method="post" action="/api/v1/submissions' . ($isEmbedded ? '?embed=wix' : '') . '" novalidate>';
    echo '<input type="hidden" name="_csrf" value="' . h($csrf) . '">';
    echo '<input type="hidden" name="sourcePage" value="' . h($sourcePage) . '">';
    echo '<div class="honeypot" aria-hidden="true"><label for="website">Website</label><input id="website" name="website" type="text" tabindex="-1" autocomplete="off"></div>';

    if (isset($errors['form']) || isset($errors['contact'])) {
        echo '<div class="form-error" role="alert">' . h($errors['form'] ?? $errors['contact']) . '</div>';
    }

    echo '<fieldset><legend>About you</legend><div class="grid">';
    echo '<div class="field"><label>First name<input class="' . $errorClass('firstName') . '" name="firstName" autocomplete="given-name" maxlength="100" required value="' . h($values['firstName'] ?? '') . '"' . $describedBy('firstName') . '></label>';
    echo $fieldError('firstName') . '</div>';
    echo '<div class="field"><label>Last name<input class="' . $errorClass('lastName') . '" name="lastName" autocomplete="family-name" maxlength="100" required value="' . h($values['lastName'] ?? '') . '"' . $describedBy('lastName') . '></label>';
    echo $fieldError('lastName') . '</div>';
    echo '<div class="field"><label>Email address<input class="' . $errorClass('email') . '" name="email" type="email" autocomplete="email" maxlength="254" value="' . h($values['email'] ?? '') . '"' . $describedBy('email') . '></label>';
    echo $fieldError('email') . '</div>';
    echo '<div class="field"><label>Mobile phone<input class="' . $errorClass('mobilePhone') . '" name="mobilePhone" type="tel" autocomplete="tel" maxlength="40" value="' . h($values['mobilePhone'] ?? '') . '"' . $describedBy('mobilePhone') . '></label>';
    echo $fieldError('mobilePhone') . '</div>';
    echo '</div><p class="hint">Provide at least an email address or mobile phone number.</p></fieldset>';

    $interests = [
        'events' => 'Temple events and festivals',
        'newsletter' => 'Temple news',
        'classes' => 'Classes and spiritual education',
        'volunteering' => 'Seva and volunteer opportunities',
        'children-youth' => 'Children and youth programs',
        'bhakti-vriksha' => 'Bhakti Vriksha groups',
    ];
    echo '<fieldset><legend>What interests you?</legend><div class="check-grid">';
    foreach ($interests as $value => $label) {
        echo '<label class="check"><input type="checkbox" name="interests[]" value="' . h($value) . '"' . isChecked($values, 'interests', $value) . '><span>' . h($label) . '</span></label>';
    }
    echo '</div></fieldset>';

    echo '<fieldset><legend>Communication choices</legend>';
    echo '<p class="hint">Each channel is optional and recorded separately.</p>';
    echo '<label class="check"><input type="checkbox" name="emailConsent" value="1"' . isChecked($values, 'emailConsent') . '><span>I agree to receive temple updates by email.</span></label>';
    echo $fieldError('emailConsent');
    echo '<label class="check"><input type="checkbox" name="whatsAppConsent" value="1"' . isChecked($values, 'whatsAppConsent') . '><span>I agree to receive temple updates through WhatsApp.</span></label>';
    echo $fieldError('whatsAppConsent');
    echo '</fieldset>';

    echo '<label class="notes">Anything else you would like us to know?<textarea name="notes" rows="4" maxlength="1000">' . h($values['notes'] ?? '') . '</textarea></label>';
    echo '<label class="check privacy"><input type="checkbox" name="privacyAcknowledged" value="1" required' . isChecked($values, 'privacyAcknowledged') . '><span>I understand that authorized temple coordinators will review this information to respond to my request and manage the communication choices above.</span></label>';
    echo $fieldError('privacyAcknowledged');
    echo '<button class="button" type="submit">Send my information</button>';
    echo '<p class="privacy-copy">Submitting this form does not create a member login or subscribe you to a channel you did not select.</p>';
    echo '</form></main></body></html>';
    exit;
}
