<?php

declare(strict_types=1);

use Iskcon\PublicIntake\FileRateLimiter;
use Iskcon\PublicIntake\JsonlSubmissionStore;
use Iskcon\PublicIntake\ValidationException;

use function Iskcon\PublicIntake\buildSubmission;

require dirname(__DIR__) . '/src/Intake.php';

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
$hashKey = getenv('ISKCON_INTAKE_HASH_KEY') ?: 'local-development-key-change-before-production';
$allowedOrigins = array_values(array_filter(array_map(
    'trim',
    explode(',', getenv('ISKCON_INTAKE_ALLOWED_ORIGINS') ?: 'https://www.roundrockiskcon.com,https://roundrockiskcon.com')
)));

header('X-Content-Type-Options: nosniff');
header_remove('X-Powered-By');
header('Referrer-Policy: strict-origin-when-cross-origin');
header("Permissions-Policy: camera=(), microphone=(), geolocation=()");
header("Content-Security-Policy: default-src 'self'; base-uri 'none'; object-src 'none'; style-src 'self'; img-src 'self' data:; form-action 'self'; frame-ancestors https://www.roundrockiskcon.com https://roundrockiskcon.com");
if ($isProduction) {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

if ($isProduction && strlen($hashKey) < 32) {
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
session_set_cookie_params([
    'httponly' => true,
    'secure' => $isHttps,
    'samesite' => 'Lax',
]);
session_start();

if (($route === '/' || $route === '/join') && $method === 'GET') {
    $_SESSION['intake_csrf'] = bin2hex(random_bytes(24));
    renderForm([], [], (string) $_SESSION['intake_csrf'], $environment);
}

if ($route === '/api/v1/submissions' && $method === 'POST') {
    $contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($contentLength > 32_768) {
        sendJson(413, ['status' => 'invalid', 'message' => 'The submission is too large.']);
    }

    $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
    $isJson = str_contains($contentType, 'application/json');
    $input = $isJson ? decodeJsonBody() : $_POST;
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
                $environment
            );
        }
    } elseif ($isProduction && $origin === '') {
        sendJson(403, ['status' => 'forbidden', 'message' => 'A permitted website origin is required.']);
    }

    // A filled honeypot receives a generic success response but is not persisted.
    if (trim((string) ($input['website'] ?? '')) !== '') {
        respondToSubmissionSuccess('accepted', $wantsJson);
    }

    $rateLimiter = new FileRateLimiter($rateLimitPath, $hashKey);
    $clientIdentity = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    if (!$rateLimiter->allow($clientIdentity, 5, 3600)) {
        respondToSubmissionError(
            429,
            ['form' => 'Too many submissions were received. Please try again later.'],
            $input,
            $wantsJson,
            $environment
        );
    }

    try {
        $submission = buildSubmission($input, $hashKey);
        $stored = (new JsonlSubmissionStore($storagePath))->append($submission);
        unset($_SESSION['intake_csrf']);
        respondToSubmissionSuccess((string) $stored['id'], $wantsJson);
    } catch (ValidationException $error) {
        respondToSubmissionError(422, $error->errors(), $input, $wantsJson, $environment);
    } catch (Throwable $error) {
        error_log('Public intake failure: ' . $error->getMessage());
        respondToSubmissionError(
            500,
            ['form' => 'We could not save your information. Please try again later.'],
            $input,
            $wantsJson,
            $environment
        );
    }
}

if (str_starts_with($route, '/api/')) {
    sendJson(404, ['status' => 'not_found', 'message' => 'Endpoint not found.']);
}

http_response_code(404);
header('Content-Type: text/html; charset=utf-8');
echo '<!doctype html><title>Page not found</title><h1>Page not found</h1>';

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
function respondToSubmissionSuccess(string $submissionId, bool $wantsJson): never
{
    if ($wantsJson) {
        sendJson(202, [
            'status' => 'accepted',
            'submissionId' => $submissionId,
            'message' => 'Your information was received for review.',
        ]);
    }

    http_response_code(202);
    header('Content-Type: text/html; charset=utf-8');
    echo <<<'HTML'
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Thank you | ISKCON of Round Rock</title>
  <link rel="stylesheet" href="/assets/intake.css">
</head>
<body>
  <main class="shell shell--message">
    <section class="card message-card">
      <div class="eyebrow">ISKCON of Round Rock</div>
      <h1>Thank you</h1>
      <p>Your information was received and will be reviewed by an authorized temple coordinator.</p>
      <a class="button" href="/">Submit another response</a>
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
    string $environment
): never {
    if ($wantsJson) {
        sendJson($status, ['status' => 'invalid', 'errors' => $errors]);
    }

    http_response_code($status);
    $_SESSION['intake_csrf'] = bin2hex(random_bytes(24));
    renderForm($input, $errors, (string) $_SESSION['intake_csrf'], $environment);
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
function renderForm(array $values, array $errors, string $csrf, string $environment): never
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
    echo '<link rel="stylesheet" href="/assets/intake.css"></head><body>';
    echo '<main class="shell"><header class="intro"><div class="eyebrow">ISKCON of Round Rock</div>';
    echo '<h1>Stay connected</h1><p>Tell us how you would like to hear about temple programs, classes, and seva opportunities.</p></header>';
    echo $developmentNotice;
    echo '<form class="card" method="post" action="/api/v1/submissions" novalidate>';
    echo '<input type="hidden" name="_csrf" value="' . h($csrf) . '">';
    echo '<input type="hidden" name="sourcePage" value="https://www.roundrockiskcon.com">';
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
