<?php

declare(strict_types=1);

use Iskcon\TempleOperations\FileRateLimiter;
use Iskcon\TempleOperations\JsonlOperationsStore;
use Iskcon\TempleOperations\JsonNonceStore;
use Iskcon\TempleOperations\OperationsAuthenticationException;
use Iskcon\TempleOperations\OperationsValidationException;

use function Iskcon\Shared\readSecret;
use function Iskcon\TempleOperations\buildRecord;
use function Iskcon\TempleOperations\canManageKind;
use function Iskcon\TempleOperations\donorWallEntries;
use function Iskcon\TempleOperations\publicRecords;
use function Iskcon\TempleOperations\renderLayout;
use function Iskcon\TempleOperations\renderMemberDashboard;
use function Iskcon\TempleOperations\renderPledgeForm;
use function Iskcon\TempleOperations\renderPublicHome;
use function Iskcon\TempleOperations\renderRegistrationForm;
use function Iskcon\TempleOperations\renderStaffDashboard;
use function Iskcon\TempleOperations\renderVolunteerForm;
use function Iskcon\TempleOperations\respondToFamilyLinkRequest;
use function Iskcon\TempleOperations\updateRecord;
use function Iskcon\TempleOperations\verifyAccessAssertion;
use function Iskcon\TempleOperations\websiteStarterTemplates;
use function Iskcon\WebsiteIntegration\isWebsiteEmbedRequest;
use function Iskcon\WebsiteIntegration\normalizeWebsiteOrigins;
use function Iskcon\WebsiteIntegration\websiteFrameAncestorsPolicy;
use function Iskcon\WebsiteIntegration\withCurrentWebsiteOrigin;

require dirname(__DIR__) . '/src/TempleOperations.php';
require dirname(__DIR__) . '/src/Templates.php';
require dirname(__DIR__, 2) . '/shared/Secrets.php';
require dirname(__DIR__, 2) . '/shared/WebsiteIntegration.php';

$path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
$staticFile = __DIR__ . $path;
if (PHP_SAPI === 'cli-server' && $path !== '/' && is_file($staticFile)) {
    return false;
}

$projectRoot = dirname(__DIR__, 3);
$environment = getenv('ISKCON_OPERATIONS_ENV') ?: 'development';
$isProduction = $environment === 'production';
$storagePath = getenv('ISKCON_OPERATIONS_STORAGE_PATH') ?: $projectRoot . '/.local/temple-operations/events.jsonl';
$noncePath = getenv('ISKCON_OPERATIONS_NONCE_PATH') ?: $projectRoot . '/.local/temple-operations/nonces.json';
$rateLimitPath = getenv('ISKCON_OPERATIONS_RATE_LIMIT_PATH') ?: $projectRoot . '/.local/temple-operations/rate-limits.json';
try {
    $accessKey = readSecret('ISKCON_OPERATIONS_SSO_KEY');
} catch (RuntimeException $error) {
    error_log('Temple Operations configuration error: secret source is unavailable.');
    $accessKey = '';
}
if (!$isProduction && $accessKey === '') {
    $accessKey = 'local-operations-sso-key-do-not-use-in-production-2026';
}
$publicServiceOrigins = normalizeWebsiteOrigins(
    (string) getenv('ISKCON_OPERATIONS_PUBLIC_ORIGIN'),
    $isProduction
);
$configurationReady = strlen($accessKey) >= 32 && (!$isProduction || $publicServiceOrigins !== []);
$store = new JsonlOperationsStore($storagePath);
$nonceStore = new JsonNonceStore($noncePath);
$rateLimiter = new FileRateLimiter($rateLimitPath, $accessKey !== '' ? $accessKey : str_repeat('0', 32));
$isEmbedded = isWebsiteEmbedRequest($_GET);

ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_name('iskcon_temple_operations');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => $isProduction,
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

/** @param array<string, string> $extraHeaders */
function sendHtml(string $html, int $status = 200, array $extraHeaders = [], bool $allowEmbedding = false): never
{
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('Pragma: no-cache');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('X-Content-Type-Options: nosniff');
    $frameAncestors = $allowEmbedding
        ? websiteFrameAncestorsPolicy(embeddedOrigins())
        : "'none'";
    header("Content-Security-Policy: default-src 'none'; base-uri 'none'; form-action 'self'; img-src 'self'; style-src 'self'; frame-ancestors {$frameAncestors}");
    foreach ($extraHeaders as $name => $value) {
        header($name . ': ' . $value);
    }
    echo $html;
    exit;
}

/** @param array<string, mixed> $body */
function sendJson(int $status, array $body, ?string $allowOrigin = null): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
    if ($allowOrigin !== null) {
        header('Access-Control-Allow-Origin: ' . $allowOrigin);
        header('Vary: Origin');
    }
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    exit;
}

function redirectTo(string $path): never
{
    header('Location: ' . $path, true, 303);
    exit;
}

function csrfToken(): string
{
    if (!is_string($_SESSION['csrf_token'] ?? null) || strlen($_SESSION['csrf_token']) !== 64) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function validCsrf(array $input): bool
{
    $expected = is_string($_SESSION['csrf_token'] ?? null) ? $_SESSION['csrf_token'] : '';
    $provided = is_string($input['csrf_token'] ?? null) ? $input['csrf_token'] : '';
    return $expected !== '' && $provided !== '' && hash_equals($expected, $provided);
}

/** @return string[] */
function allowedOrigins(): array
{
    $isProductionEnvironment = (getenv('ISKCON_OPERATIONS_ENV') ?: 'development') === 'production';
    $origins = array_values(array_unique(array_merge(
        normalizeWebsiteOrigins((string) getenv('ISKCON_OPERATIONS_ALLOWED_ORIGINS'), $isProductionEnvironment),
        normalizeWebsiteOrigins((string) getenv('ISKCON_OPERATIONS_PUBLIC_ORIGIN'), $isProductionEnvironment)
    )));
    return $isProductionEnvironment ? $origins : withCurrentWebsiteOrigin(
        $origins,
        $_SERVER
    );
}

/** @return string[] */
function embeddedOrigins(): array
{
    $configured = (string) getenv('ISKCON_OPERATIONS_EMBED_ORIGINS');
    if ($configured === '') {
        $configured = (string) getenv('ISKCON_OPERATIONS_ALLOWED_ORIGINS');
    }

    return normalizeWebsiteOrigins(
        $configured,
        (getenv('ISKCON_OPERATIONS_ENV') ?: 'development') === 'production'
    );
}

function requestOriginIsAllowed(): bool
{
    $origin = rtrim(trim((string) ($_SERVER['HTTP_ORIGIN'] ?? '')), '/');
    if ($origin === '') {
        $referer = (string) ($_SERVER['HTTP_REFERER'] ?? '');
        $parts = parse_url($referer);
        if (is_array($parts) && isset($parts['scheme'], $parts['host'])) {
            $origin = strtolower((string) $parts['scheme']) . '://' . strtolower((string) $parts['host']);
            if (isset($parts['port'])) {
                $origin .= ':' . (int) $parts['port'];
            }
        }
    }
    return $origin !== '' && in_array($origin, allowedOrigins(), true);
}

/** @return array<string, mixed>|null */
function currentIdentity(): ?array
{
    $identity = $_SESSION['temple_identity'] ?? null;
    if (!is_array($identity) || !isset($identity['sub'], $identity['roles'])) {
        return null;
    }
    if ((int) ($_SESSION['last_seen'] ?? 0) < time() - 3600) {
        unset($_SESSION['temple_identity'], $_SESSION['last_seen']);
        return null;
    }
    $_SESSION['last_seen'] = time();
    return $identity;
}

/** @return array<string, mixed> */
function requireMember(): array
{
    $identity = currentIdentity();
    if ($identity === null || !in_array('member', $identity['roles'], true)) {
        sendHtml(renderLayout('Member sign-in required', '<section class="narrow"><h1>Open this page from your CRM account</h1><p>Use the <strong>My temple</strong> link after signing in so your identity can be verified safely.</p></section>', 'public'), 401);
    }
    return $identity;
}

/** @return array<string, mixed> */
function requireStaff(): array
{
    $identity = requireMember();
    $staffRoles = array_intersect($identity['roles'], \Iskcon\TempleOperations\STAFF_ROLES);
    if ($staffRoles === []) {
        sendHtml(renderLayout('Access denied', '<section class="narrow"><h1>Nominated access required</h1><p>Your account is valid, but it has not been nominated for a Temple Operations access group.</p></section>', 'member'), 403);
    }
    return $identity;
}

function takeFlash(): ?string
{
    $message = is_string($_SESSION['flash'] ?? null) ? $_SESSION['flash'] : null;
    unset($_SESSION['flash']);
    return $message;
}

function publicClientIdentity(): string
{
    $address = trim((string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
    return preg_match('/^[0-9a-f:.]{2,64}$/i', $address) === 1 ? $address : 'unknown';
}

if ($path === '/health' || $path === '/api/v1/health') {
    sendJson($configurationReady || !$isProduction ? 200 : 503, [
        'status' => $configurationReady || !$isProduction ? 'ok' : 'unhealthy',
        'service' => 'iskcon-temple-operations',
        'schemaVersion' => 1,
    ]);
}

if ($path === '/api/v1/site-feed' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    $origin = rtrim(trim((string) ($_SERVER['HTTP_ORIGIN'] ?? '')), '/');
    $allowOrigin = $origin !== '' && in_array($origin, allowedOrigins(), true) ? $origin : null;
    $records = $store->all();
    $offerings = publicRecords($records, ['event', 'program'], ['published']);
    $seva = publicRecords($records, ['volunteer_shift'], ['open']);
    $campaigns = publicRecords($records, ['fundraising_campaign'], ['published']);
    $updates = publicRecords($records, ['site_content'], ['published']);
    $pledges = publicRecords($records, ['pledge'], ['received', 'receipted']);
    $publicFields = static function (array $record): array {
        $safeFields = [
            'event' => ['title', 'summary', 'startAt', 'endAt', 'location', 'recurrence', 'capacity', 'parkingNotes', 'prasadamPlan', 'status'],
            'program' => ['title', 'summary', 'learningTrack', 'ageRange', 'term', 'schedule', 'location', 'instructor', 'resourceUrl', 'capacity', 'waitlistEnabled', 'status'],
            'volunteer_shift' => ['title', 'eventName', 'startAt', 'endAt', 'location', 'skill', 'capacity', 'status'],
            'fundraising_campaign' => ['title', 'summary', 'goal', 'currency', 'allowedMethods', 'donorWallThreshold', 'status'],
            'site_content' => ['title', 'summary', 'contentType', 'linkUrl', 'publishStart', 'publishEnd', 'status'],
        ];
        $kind = (string) $record['kind'];
        return [
            'id' => $record['id'],
            'kind' => $kind,
            'updatedAt' => $record['updatedAt'],
            'data' => array_intersect_key($record['data'], array_flip($safeFields[$kind] ?? [])),
        ];
    };
    sendJson(200, [
        'schemaVersion' => 1,
        'generatedAt' => gmdate(DATE_ATOM),
        'offerings' => array_map($publicFields, $offerings),
        'sevaOpportunities' => array_map($publicFields, $seva),
        'campaigns' => array_map($publicFields, $campaigns),
        'updates' => array_map($publicFields, $updates),
        'donorWall' => donorWallEntries($campaigns, $pledges),
    ], $allowOrigin);
}

if (in_array($path, ['/staff/sso', '/member/sso'], true) && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!$configurationReady) {
        sendHtml(renderLayout('Service unavailable', '<section class="narrow"><h1>Temple Operations is not configured</h1><p>No session was created.</p></section>', 'public'), 503);
    }
    try {
        $assertion = is_string($_POST['assertion'] ?? null) ? $_POST['assertion'] : '';
        $claims = verifyAccessAssertion($assertion, $accessKey);
        if (!$nonceStore->consume((string) $claims['jti'], (int) $claims['exp'])) {
            throw new OperationsAuthenticationException('The access assertion has already been used.');
        }
        if ($path === '/staff/sso' && array_intersect($claims['roles'], \Iskcon\TempleOperations\STAFF_ROLES) === []) {
            throw new OperationsAuthenticationException('A nominated staff role is required.');
        }
        session_regenerate_id(true);
        $_SESSION['temple_identity'] = [
            'sub' => $claims['sub'],
            'name' => $claims['name'],
            'email' => $claims['email'],
            'roles' => $claims['roles'],
        ];
        $_SESSION['last_seen'] = time();
        redirectTo($path === '/staff/sso' ? '/staff' : '/member');
    } catch (Throwable $error) {
        error_log('Temple Operations sign-on failed without logging the assertion.');
        sendHtml(renderLayout('Sign-in failed', '<section class="narrow"><h1>Sign-in could not be verified</h1><p>Return to the CRM and try the Temple Operations link again.</p></section>', 'public'), 403);
    }
}

if ($path === '/staff' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    $identity = requireStaff();
    sendHtml(renderStaffDashboard($store->all(), $identity, csrfToken(), takeFlash()));
}

if ($path === '/member' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    $identity = requireMember();
    sendHtml(renderMemberDashboard($store->all(), $identity, csrfToken(), takeFlash()));
}

if ($path === '/member/family/invitations' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $identity = requireMember();
    $records = $store->all();
    if (!validCsrf($_POST)) {
        sendHtml(renderMemberDashboard($records, $identity, csrfToken(), null, ['security' => 'The form expired. Reload the member portal and try again.']), 403);
    }
    if (!$rateLimiter->allow('member-family-create|' . (string) $identity['sub'], 6, 86400)) {
        sendHtml(renderMemberDashboard($records, $identity, csrfToken(), null, ['rate' => 'Too many household invitations were attempted today. Please contact the temple if help is needed.']), 429);
    }
    try {
        $requesterEmail = \Iskcon\TempleOperations\normalizeEmail($identity['email'] ?? '');
        $inviteeEmail = \Iskcon\TempleOperations\normalizeEmail($_POST['inviteeEmail'] ?? '');
        if ($requesterEmail === null || $requesterEmail === '' || $inviteeEmail === null || $inviteeEmail === '') {
            throw new OperationsValidationException(['email' => 'Both member accounts need valid email addresses.']);
        }
        foreach ($records as $existing) {
            if (($existing['kind'] ?? '') !== 'family_link_request' || !is_array($existing['data'] ?? null)) {
                continue;
            }
            $data = $existing['data'];
            $samePair = (
                ($data['requesterEmail'] ?? '') === $requesterEmail
                && ($data['inviteeEmail'] ?? '') === $inviteeEmail
            ) || (
                ($data['requesterEmail'] ?? '') === $inviteeEmail
                && ($data['inviteeEmail'] ?? '') === $requesterEmail
            );
            if ($samePair && in_array($data['status'] ?? '', ['pending_member', 'pending_staff', 'approved'], true)) {
                throw new OperationsValidationException(['duplicate' => 'An active or approved household request already exists between these accounts.']);
            }
        }
        $record = buildRecord('family_link_request', [
            'requesterCrmPersonId' => (string) $identity['sub'],
            'requesterName' => (string) ($identity['name'] ?? ''),
            'requesterEmail' => $requesterEmail,
            'inviteeEmail' => $inviteeEmail,
            'inviteeCrmPersonId' => '',
            'inviteeName' => '',
            'relationship' => $_POST['relationship'] ?? '',
            'note' => $_POST['note'] ?? '',
            'adultAccountConfirmed' => $_POST['adultAccountConfirmed'] ?? '',
            'respondedAt' => '',
            'staffNotes' => '',
            'status' => 'pending_member',
        ], (string) $identity['sub'], 'member');
        $store->save($record, 'created');
        $_SESSION['flash'] = 'The household invitation is ready. The other adult member must sign in and accept it before staff can review the connection.';
        redirectTo('/member');
    } catch (OperationsValidationException $error) {
        sendHtml(renderMemberDashboard($records, $identity, csrfToken(), null, $error->errors), 422);
    } catch (Throwable $error) {
        error_log('Temple Operations family invitation failed: ' . $error::class);
        sendHtml(renderMemberDashboard($records, $identity, csrfToken(), null, ['save' => 'The household invitation could not be saved. No partial change was made.']), 500);
    }
}

if ($path === '/member/family/respond' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $identity = requireMember();
    $records = $store->all();
    if (!validCsrf($_POST)) {
        sendHtml(renderMemberDashboard($records, $identity, csrfToken(), null, ['security' => 'The form expired. Reload the member portal and try again.']), 403);
    }
    if (!$rateLimiter->allow('member-family-respond|' . (string) $identity['sub'], 12, 86400)) {
        sendHtml(renderMemberDashboard($records, $identity, csrfToken(), null, ['rate' => 'Too many household responses were attempted today. Please contact the temple if help is needed.']), 429);
    }
    $id = is_string($_POST['id'] ?? null) ? strtolower($_POST['id']) : '';
    $existing = preg_match('/^[a-f0-9-]{36}$/', $id) === 1 ? $store->find($id) : null;
    try {
        if ($existing === null) {
            throw new OperationsValidationException(['request' => 'The household request was not found.']);
        }
        $decision = is_string($_POST['decision'] ?? null) ? $_POST['decision'] : '';
        $updated = respondToFamilyLinkRequest($existing, $identity, $decision);
        $store->save($updated, 'updated');
        $_SESSION['flash'] = match ($decision) {
            'accept' => 'You accepted the invitation. A nominated devotee-care coordinator must now review it.',
            'decline' => 'The household invitation was declined.',
            default => 'The household request was cancelled.',
        };
        redirectTo('/member');
    } catch (OperationsValidationException $error) {
        sendHtml(renderMemberDashboard($records, $identity, csrfToken(), null, $error->errors), 422);
    } catch (Throwable $error) {
        error_log('Temple Operations family response failed: ' . $error::class);
        sendHtml(renderMemberDashboard($records, $identity, csrfToken(), null, ['save' => 'The household response could not be saved.']), 500);
    }
}

if ($path === '/staff/records' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $identity = requireStaff();
    if (!validCsrf($_POST)) {
        sendHtml(renderStaffDashboard($store->all(), $identity, csrfToken(), null, ['security' => 'The form expired. Reload the page and try again.']), 403);
    }
    $kind = is_string($_POST['kind'] ?? null) ? $_POST['kind'] : '';
    if (!canManageKind($identity['roles'], $kind)) {
        sendHtml(renderLayout('Access denied', '<section class="narrow"><h1>Access denied</h1><p>Your nominated role cannot create this record type.</p></section>', 'staff', $identity['roles']), 403);
    }
    try {
        $input = $_POST;
        if ($kind === 'class_update') {
            $program = $store->find((string) ($_POST['programId'] ?? ''));
            if ($program === null || ($program['kind'] ?? '') !== 'program') {
                throw new OperationsValidationException(['programId' => 'Choose an existing class or program record ID.']);
            }
            $input['programTitle'] = (string) ($program['data']['title'] ?? 'Class program');
        }
        $record = buildRecord($kind, $input, (string) $identity['sub']);
        $store->save($record, 'created');
        $_SESSION['flash'] = 'The ' . strtolower((string) (\Iskcon\TempleOperations\recordDefinitions()[$kind]['label'] ?? 'record')) . ' was created.';
        redirectTo('/staff');
    } catch (OperationsValidationException $error) {
        sendHtml(renderStaffDashboard($store->all(), $identity, csrfToken(), null, $error->errors), 422);
    } catch (Throwable $error) {
        error_log('Temple Operations record creation failed: ' . $error::class);
        sendHtml(renderStaffDashboard($store->all(), $identity, csrfToken(), null, ['save' => 'The record could not be saved. No partial change was made.']), 500);
    }
}

if ($path === '/staff/records/update' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $identity = requireStaff();
    if (!validCsrf($_POST)) {
        sendHtml(renderStaffDashboard($store->all(), $identity, csrfToken(), null, ['security' => 'The form expired. Reload the page and try again.']), 403);
    }
    $id = is_string($_POST['id'] ?? null) ? strtolower($_POST['id']) : '';
    $existing = preg_match('/^[a-f0-9-]{36}$/', $id) === 1 ? $store->find($id) : null;
    if ($existing === null) {
        sendHtml(renderStaffDashboard($store->all(), $identity, csrfToken(), null, ['record' => 'The selected record was not found.']), 404);
    }
    if (!canManageKind($identity['roles'], (string) $existing['kind'])) {
        sendHtml(renderLayout('Access denied', '<section class="narrow"><h1>Access denied</h1><p>Your nominated role cannot update this record.</p></section>', 'staff', $identity['roles']), 403);
    }
    try {
        $updated = updateRecord($existing, $_POST, (string) $identity['sub']);
        $store->save($updated, 'updated');
        $_SESSION['flash'] = 'The record was updated and the previous revision remains in the audit log.';
        redirectTo('/staff');
    } catch (OperationsValidationException $error) {
        sendHtml(renderStaffDashboard($store->all(), $identity, csrfToken(), null, $error->errors), 422);
    } catch (Throwable $error) {
        error_log('Temple Operations record update failed: ' . $error::class);
        sendHtml(renderStaffDashboard($store->all(), $identity, csrfToken(), null, ['save' => 'The record could not be updated.']), 500);
    }
}

if ($path === '/staff/templates' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $identity = requireStaff();
    if (!validCsrf($_POST) || !in_array('admin', $identity['roles'], true)) {
        sendHtml(renderLayout('Access denied', '<section class="narrow"><h1>Administrator nomination required</h1></section>', 'staff', $identity['roles']), 403);
    }
    $records = $store->all();
    $existingTitles = [];
    foreach ($records as $record) {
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
        $store->save(buildRecord($template['kind'], $template['data'], (string) $identity['sub'], 'website-template'), 'created');
        $created++;
    }
    $_SESSION['flash'] = $created === 0 ? 'All website starter drafts already exist.' : $created . ' website starter draft(s) were created. Review every detail before publishing.';
    redirectTo('/staff');
}

if ($path === '/submit' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!validCsrf($_POST) || !requestOriginIsAllowed()) {
        sendHtml(renderLayout('Form expired', '<section class="narrow"><h1>Please reload the form</h1><p>The security check expired or the form came from an unapproved website.</p></section>', 'public', [], $isEmbedded), 403, [], $isEmbedded);
    }
    $kind = is_string($_POST['kind'] ?? null) ? $_POST['kind'] : '';
    if (!in_array($kind, \Iskcon\TempleOperations\PUBLIC_KINDS, true)) {
        sendHtml(renderLayout('Invalid form', '<section class="narrow"><h1>Unsupported form</h1></section>', 'public', [], $isEmbedded), 400, [], $isEmbedded);
    }
    if (trim((string) ($_POST['website'] ?? '')) !== '') {
        $_SESSION['flash'] = 'Thank you. Your request was received.';
        redirectTo($isEmbedded ? '/?embed=wix' : '/');
    }
    if (!$rateLimiter->allow(publicClientIdentity() . '|' . $kind, 8, 900)) {
        sendHtml(renderLayout('Please try later', '<section class="narrow"><h1>Too many recent submissions</h1><p>Please wait before trying again or contact the temple directly.</p></section>', 'public', [], $isEmbedded), 429, ['Retry-After' => '900'], $isEmbedded);
    }
    $records = $store->all();
    $input = $_POST;
    try {
        if ($kind === 'registration') {
            $offering = $store->find((string) ($_POST['offeringId'] ?? ''));
            if ($offering === null || !in_array($offering['kind'], ['event', 'program'], true) || ($offering['data']['status'] ?? '') !== 'published') {
                throw new OperationsValidationException(['offering' => 'This program is no longer accepting registrations.']);
            }
            $input['offeringTitle'] = $offering['data']['title'];
            $registrationCount = count(array_filter($records, static function (array $record) use ($offering): bool {
                return ($record['kind'] ?? '') === 'registration'
                    && ($record['data']['offeringId'] ?? '') === $offering['id']
                    && ($record['data']['status'] ?? '') !== 'cancelled';
            }));
            $capacity = (int) ($offering['data']['capacity'] ?? 0);
            if ($capacity > 0 && $registrationCount >= $capacity) {
                if ($offering['kind'] === 'program' && ($offering['data']['waitlistEnabled'] ?? false)) {
                    $input['status'] = 'waitlisted';
                } else {
                    throw new OperationsValidationException(['capacity' => 'This program or event has reached its current capacity.']);
                }
            } else {
                $input['status'] = 'submitted';
            }
        } elseif ($kind === 'volunteer_signup') {
            $shift = $store->find((string) ($_POST['shiftId'] ?? ''));
            if ($shift === null || $shift['kind'] !== 'volunteer_shift' || ($shift['data']['status'] ?? '') !== 'open') {
                throw new OperationsValidationException(['shift' => 'This seva shift is no longer accepting signups.']);
            }
            $signupCount = count(array_filter($records, static function (array $record) use ($shift): bool {
                return ($record['kind'] ?? '') === 'volunteer_signup'
                    && ($record['data']['shiftId'] ?? '') === $shift['id']
                    && ($record['data']['status'] ?? '') !== 'cancelled';
            }));
            if ($signupCount >= (int) $shift['data']['capacity']) {
                throw new OperationsValidationException(['capacity' => 'This seva shift has reached its current capacity.']);
            }
            $input['shiftTitle'] = $shift['data']['title'];
            $input['status'] = 'requested';
        } elseif ($kind === 'pledge') {
            $campaign = $store->find((string) ($_POST['campaignId'] ?? ''));
            if ($campaign === null || $campaign['kind'] !== 'fundraising_campaign' || ($campaign['data']['status'] ?? '') !== 'published') {
                throw new OperationsValidationException(['campaign' => 'This seva campaign is no longer accepting pledges.']);
            }
            $input['campaignTitle'] = $campaign['data']['title'];
            $input['currency'] = 'USD';
            $input['status'] = 'pledged';
        } else {
            $input['assignee'] = '';
            $input['followUpOn'] = '';
            $input['privateNotes'] = '';
            $input['status'] = 'new';
        }
        unset($input['crmPersonId'], $input['hours'], $input['receiptReference']);
        $record = buildRecord($kind, $input, 'public', 'website');
        $store->save($record, 'created');
        $_SESSION['flash'] = match ($kind) {
            'registration' => 'Your registration was received. A program coordinator will confirm its status.',
            'volunteer_signup' => 'Your seva request was received. A volunteer coordinator will follow up.',
            'pledge' => 'Your seva pledge was recorded. No payment credentials were collected.',
            default => 'Your inquiry was received. A nominated temple coordinator will follow up.',
        };
        redirectTo($isEmbedded ? '/?embed=wix' : '/');
    } catch (OperationsValidationException $error) {
        $csrf = csrfToken();
        if ($kind === 'registration' && isset($offering) && is_array($offering)) {
            sendHtml(renderRegistrationForm($offering, $csrf, $error->errors, $isEmbedded), 422, [], $isEmbedded);
        }
        if ($kind === 'volunteer_signup' && isset($shift) && is_array($shift)) {
            sendHtml(renderVolunteerForm($shift, $csrf, $error->errors, $isEmbedded), 422, [], $isEmbedded);
        }
        if ($kind === 'pledge' && isset($campaign) && is_array($campaign)) {
            sendHtml(renderPledgeForm($campaign, $csrf, $error->errors, $isEmbedded), 422, [], $isEmbedded);
        }
        sendHtml(renderPublicHome($records, $csrf, 'Please review the inquiry form and try again.', $isEmbedded), 422, [], $isEmbedded);
    } catch (Throwable $error) {
        error_log('Public Temple Operations submission failed: ' . $error::class);
        sendHtml(renderLayout('Unable to save', '<section class="narrow"><h1>Your request was not saved</h1><p>Please try again later. No partial record was created.</p></section>', 'public', [], $isEmbedded), 500, [], $isEmbedded);
    }
}

if ($path === '/register' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    $offering = $store->find((string) ($_GET['offering'] ?? ''));
    if ($offering === null || !in_array($offering['kind'], ['event', 'program'], true) || ($offering['data']['status'] ?? '') !== 'published') {
        sendHtml(renderLayout('Registration unavailable', '<section class="narrow"><h1>Registration is not available</h1><p>This program may be unpublished, closed, or no longer current.</p><a class="button" href="' . ($isEmbedded ? '/?embed=wix' : '/') . '">Back to programs</a></section>', 'public', [], $isEmbedded), 404, [], $isEmbedded);
    }
    sendHtml(renderRegistrationForm($offering, csrfToken(), null, $isEmbedded), 200, [], $isEmbedded);
}

if ($path === '/volunteer' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    $shift = $store->find((string) ($_GET['shift'] ?? ''));
    if ($shift === null || $shift['kind'] !== 'volunteer_shift' || ($shift['data']['status'] ?? '') !== 'open') {
        sendHtml(renderLayout('Seva signup unavailable', '<section class="narrow"><h1>This seva shift is not open</h1><a class="button" href="' . ($isEmbedded ? '/?embed=wix' : '/') . '">Back to seva opportunities</a></section>', 'public', [], $isEmbedded), 404, [], $isEmbedded);
    }
    sendHtml(renderVolunteerForm($shift, csrfToken(), null, $isEmbedded), 200, [], $isEmbedded);
}

if ($path === '/pledge' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    $campaign = $store->find((string) ($_GET['campaign'] ?? ''));
    if ($campaign === null || $campaign['kind'] !== 'fundraising_campaign' || ($campaign['data']['status'] ?? '') !== 'published') {
        sendHtml(renderLayout('Seva campaign unavailable', '<section class="narrow"><h1>This campaign is not open</h1><a class="button" href="' . ($isEmbedded ? '/?embed=wix' : '/') . '">Back to temple support</a></section>', 'public', [], $isEmbedded), 404, [], $isEmbedded);
    }
    sendHtml(renderPledgeForm($campaign, csrfToken(), null, $isEmbedded), 200, [], $isEmbedded);
}

if ($path === '/' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    sendHtml(renderPublicHome($store->all(), csrfToken(), takeFlash(), $isEmbedded), 200, [], $isEmbedded);
}

sendHtml(renderLayout('Page not found', '<section class="narrow"><h1>Page not found</h1><a class="button" href="' . ($isEmbedded ? '/?embed=wix' : '/') . '">Temple Operations home</a></section>', 'public', [], $isEmbedded), 404, [], $isEmbedded);
