<?php

declare(strict_types=1);

use Iskcon\CommunicationApproval\CampaignAuthenticationException;
use Iskcon\CommunicationApproval\CampaignValidationException;
use Iskcon\CommunicationApproval\JsonlCampaignStore;
use Iskcon\CommunicationApproval\JsonNonceStore;

use function Iskcon\CommunicationApproval\createApprovedExportClaims;
use function Iskcon\CommunicationApproval\verifyCampaignClaims;
use function Iskcon\Shared\readSecret;

require dirname(__DIR__) . '/src/Campaigns.php';
require dirname(__DIR__, 2) . '/shared/Secrets.php';

$route = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
$staticFile = __DIR__ . $route;
if (PHP_SAPI === 'cli-server' && $route !== '/' && is_file($staticFile)) {
    return false;
}

$projectRoot = dirname(__DIR__, 3);
$environment = getenv('ISKCON_CAMPAIGN_ENV') ?: 'production';
$isProduction = $environment === 'production';
$campaignPath = getenv('ISKCON_CAMPAIGN_STORAGE_PATH')
    ?: $projectRoot . '/.local/communication-campaigns/events.jsonl';
$noncePath = getenv('ISKCON_CAMPAIGN_NONCE_PATH')
    ?: $projectRoot . '/.local/communication-campaigns/nonces.json';
try {
    $campaignKey = readSecret('ISKCON_CAMPAIGN_SSO_KEY');
} catch (RuntimeException $error) {
    error_log('Campaign secret configuration rejected: ' . $error->getMessage());
    campaignUnavailable();
}
$crmLaunchUrl = safeCampaignUrl(
    (string) getenv('ISKCON_CAMPAIGN_CRM_URL'),
    $isProduction,
    'https://iskcon-round-rock-crm.ddev.site/plugins/iskcon-communications/campaigns/launch'
);
$crmDraftUrl = safeCampaignUrl(
    (string) getenv('ISKCON_CAMPAIGN_CRM_DRAFT_URL'),
    $isProduction,
    'https://iskcon-round-rock-crm.ddev.site/plugins/iskcon-communications/audiences'
);
$crmExportUrl = safeCampaignUrl(
    (string) getenv('ISKCON_CAMPAIGN_CRM_EXPORT_URL'),
    $isProduction,
    'https://iskcon-round-rock-crm.ddev.site/plugins/iskcon-communications/campaigns/export'
);
$crmOrigin = campaignOrigin($crmLaunchUrl);
if ($crmOrigin !== campaignOrigin($crmDraftUrl) || $crmOrigin !== campaignOrigin($crmExportUrl)) {
    throw new RuntimeException('The configured ChurchCRM campaign URLs must share one trusted origin.');
}
if ($isProduction && strlen($campaignKey) < 32) {
    campaignUnavailable();
}

header_remove('X-Powered-By');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
header("Content-Security-Policy: default-src 'self'; base-uri 'none'; object-src 'none'; style-src 'self'; img-src 'self' data:; form-action 'self' {$crmOrigin}; frame-ancestors 'none'");

session_name('iskcon_campaign_approval');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => $isProduction || (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$store = new JsonlCampaignStore($campaignPath);
$nonces = new JsonNonceStore($noncePath);

if ($route === '/health' && $method === 'GET') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['status' => 'ok'], JSON_UNESCAPED_SLASHES);
    exit;
}

function campaignUnavailable(): never
{
    header_remove('X-Powered-By');
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    http_response_code(503);
    echo json_encode(['status' => 'unavailable'], JSON_UNESCAPED_SLASHES);
    exit;
}

if ($route === '/admin/sso' && $method === 'POST') {
    try {
        $claims = verifyCampaignClaims(
            (string) ($_POST['assertion'] ?? ''),
            $campaignKey,
            'iskcon-round-rock-crm',
            'iskcon-communication-campaigns',
            'campaign-access',
            90
        );
        if (!$nonces->consume((string) $claims['jti'], (int) $claims['exp'])) {
            throw new CampaignAuthenticationException('This campaign sign-on handoff was already used.');
        }
        establishCampaignSession($claims);
        header('Location: /admin/campaigns', true, 303);
        exit;
    } catch (Throwable $error) {
        error_log('Campaign sign-on rejected: ' . $error->getMessage());
        renderCampaignAccessMessage(403, 'Campaign access was not accepted', 'Open Communication campaigns from ChurchCRM and try again.', $crmLaunchUrl);
    }
}

if ($route === '/admin/campaigns/import' && $method === 'POST') {
    try {
        $claims = verifyCampaignClaims(
            (string) ($_POST['assertion'] ?? ''),
            $campaignKey,
            'iskcon-round-rock-crm',
            'iskcon-communication-campaigns',
            'campaign-draft',
            90
        );
        $roles = is_array($claims['roles'] ?? null) ? array_map('strval', $claims['roles']) : [];
        if (!in_array('coordinator', $roles, true)) {
            throw new CampaignAuthenticationException('A nominated coordinator is required to import a campaign draft.');
        }
        if (!$nonces->consume((string) $claims['jti'], (int) $claims['exp'])) {
            throw new CampaignAuthenticationException('This campaign draft handoff was already used.');
        }
        $event = $store->createDraft($claims);
        establishCampaignSession($claims);
        $_SESSION['campaign_flash'] = 'The campaign draft was saved. Submit it when it is ready for a separate approver.';
        header('Location: /admin/campaigns/' . rawurlencode((string) $event['campaignId']), true, 303);
        exit;
    } catch (CampaignAuthenticationException|CampaignValidationException $error) {
        error_log('Campaign draft rejected: ' . $error->getMessage());
        renderCampaignAccessMessage(400, 'Campaign draft was not saved', $error->getMessage(), $crmLaunchUrl);
    } catch (Throwable $error) {
        error_log('Campaign draft import failed: ' . $error->getMessage());
        renderCampaignAccessMessage(500, 'Campaign draft was not saved', 'No campaign was changed. Open Communication campaigns from ChurchCRM and try again.', $crmLaunchUrl);
    }
}

if ($route === '/admin/campaigns' && $method === 'GET') {
    $userId = requireCampaignUser($crmLaunchUrl);
    try {
        $campaigns = visibleCampaigns($store->all(), $userId, currentCampaignRoles());
        renderCampaignDashboard($campaigns, $userId, currentCampaignRoles(), $environment, $crmDraftUrl, $crmLaunchUrl);
    } catch (Throwable $error) {
        error_log('Campaign dashboard failure: ' . $error->getMessage());
        renderCampaignAccessMessage(500, 'Campaigns could not be opened', 'No campaign data was changed. Please try again later.', $crmLaunchUrl);
    }
}

if (preg_match('#^/admin/campaigns/([a-f0-9-]{36})$#', $route, $matches) === 1 && $method === 'GET') {
    $userId = requireCampaignUser($crmLaunchUrl);
    try {
        $campaign = $store->find($matches[1]);
        requireCampaignVisibility($campaign, $userId, currentCampaignRoles());
        renderCampaignDetail(
            $campaign,
            $userId,
            currentCampaignRoles(),
            (string) ($_SESSION['campaign_csrf'] ?? ''),
            $environment,
            $crmExportUrl,
            $crmLaunchUrl,
            $campaignKey
        );
    } catch (CampaignValidationException $error) {
        renderCampaignAccessMessage(404, 'Campaign not found', $error->getMessage(), $crmLaunchUrl);
    } catch (Throwable $error) {
        error_log('Campaign detail failure: ' . $error->getMessage());
        renderCampaignAccessMessage(500, 'Campaign could not be opened', 'No campaign data was changed. Please try again later.', $crmLaunchUrl);
    }
}

if (preg_match('#^/admin/campaigns/([a-f0-9-]{36})/submit$#', $route, $matches) === 1 && $method === 'POST') {
    $userId = requireCampaignUser($crmLaunchUrl);
    requireCampaignCsrf((string) ($_POST['_csrf'] ?? ''), $crmLaunchUrl);
    requireCampaignRole('coordinator', $crmLaunchUrl);
    try {
        $store->submit($matches[1], $userId);
        $_SESSION['campaign_flash'] = 'The campaign was submitted for approval.';
    } catch (CampaignValidationException $error) {
        $_SESSION['campaign_flash_error'] = $error->getMessage();
    } catch (Throwable $error) {
        error_log('Campaign submit failure: ' . $error->getMessage());
        $_SESSION['campaign_flash_error'] = 'The campaign could not be submitted. No approval status changed.';
    }
    header('Location: /admin/campaigns/' . rawurlencode($matches[1]), true, 303);
    exit;
}

if (preg_match('#^/admin/campaigns/([a-f0-9-]{36})/decision$#', $route, $matches) === 1 && $method === 'POST') {
    $userId = requireCampaignUser($crmLaunchUrl);
    requireCampaignCsrf((string) ($_POST['_csrf'] ?? ''), $crmLaunchUrl);
    requireCampaignRole('approver', $crmLaunchUrl);
    try {
        $store->decide(
            $matches[1],
            (string) ($_POST['decision'] ?? ''),
            (string) ($_POST['note'] ?? ''),
            $userId
        );
        $_SESSION['campaign_flash'] = 'The campaign decision was recorded.';
    } catch (CampaignValidationException $error) {
        $_SESSION['campaign_flash_error'] = $error->getMessage();
    } catch (Throwable $error) {
        error_log('Campaign decision failure: ' . $error->getMessage());
        $_SESSION['campaign_flash_error'] = 'The decision could not be saved. No approval status changed.';
    }
    header('Location: /admin/campaigns/' . rawurlencode($matches[1]), true, 303);
    exit;
}

if ($route === '/admin/logout' && $method === 'POST') {
    requireCampaignUser($crmLaunchUrl);
    requireCampaignCsrf((string) ($_POST['_csrf'] ?? ''), $crmLaunchUrl);
    $_SESSION = [];
    session_regenerate_id(true);
    renderCampaignAccessMessage(200, 'Signed out of campaign approval', 'Your ChurchCRM login is unchanged.', $crmLaunchUrl);
}

http_response_code(404);
header('Content-Type: text/html; charset=utf-8');
echo '<!doctype html><title>Page not found</title><h1>Page not found</h1>';

/** @param array<string, mixed> $claims */
function establishCampaignSession(array $claims): void
{
    $userId = filter_var($claims['sub'] ?? null, FILTER_VALIDATE_INT);
    $roles = is_array($claims['roles'] ?? null) ? array_values(array_unique(array_intersect(
        array_map('strval', $claims['roles']),
        ['coordinator', 'approver']
    ))) : [];
    if (!is_int($userId) || $userId < 1 || $roles === []) {
        throw new CampaignAuthenticationException('The campaign role assignment is invalid.');
    }
    session_regenerate_id(true);
    $_SESSION['campaign_user_id'] = $userId;
    $_SESSION['campaign_roles'] = $roles;
    $_SESSION['campaign_expires_at'] = time() + 1800;
    $_SESSION['campaign_csrf'] = bin2hex(random_bytes(24));
}

function requireCampaignUser(string $crmLaunchUrl): int
{
    $userId = filter_var($_SESSION['campaign_user_id'] ?? null, FILTER_VALIDATE_INT);
    $expiresAt = filter_var($_SESSION['campaign_expires_at'] ?? null, FILTER_VALIDATE_INT);
    if (!is_int($userId) || $userId < 1 || !is_int($expiresAt) || $expiresAt < time()) {
        unset($_SESSION['campaign_user_id'], $_SESSION['campaign_roles'], $_SESSION['campaign_expires_at'], $_SESSION['campaign_csrf']);
        renderCampaignAccessMessage(401, 'Campaign session expired', 'Open Communication campaigns from ChurchCRM to verify your current nomination.', $crmLaunchUrl);
    }
    return $userId;
}

/** @return string[] */
function currentCampaignRoles(): array
{
    $roles = is_array($_SESSION['campaign_roles'] ?? null) ? array_map('strval', $_SESSION['campaign_roles']) : [];
    return array_values(array_intersect($roles, ['coordinator', 'approver']));
}

function requireCampaignRole(string $role, string $crmLaunchUrl): void
{
    if (!in_array($role, currentCampaignRoles(), true)) {
        renderCampaignAccessMessage(403, 'Campaign role required', 'Your currently nominated role cannot perform this action.', $crmLaunchUrl);
    }
}

function requireCampaignCsrf(string $provided, string $crmLaunchUrl): void
{
    $expected = (string) ($_SESSION['campaign_csrf'] ?? '');
    if ($expected === '' || $provided === '' || !hash_equals($expected, $provided)) {
        renderCampaignAccessMessage(403, 'Campaign form expired', 'Return to the campaign and try again.', $crmLaunchUrl);
    }
}

/** @param array<string, array<string, mixed>> $campaigns
 *  @param string[] $roles
 *  @return array<int, array<string, mixed>>
 */
function visibleCampaigns(array $campaigns, int $userId, array $roles): array
{
    $visible = array_values(array_filter($campaigns, static function (array $campaign) use ($userId, $roles): bool {
        return (in_array('coordinator', $roles, true) && (int) ($campaign['creatorId'] ?? 0) === $userId)
            || (in_array('approver', $roles, true) && ($campaign['status'] ?? '') !== 'draft');
    }));
    usort($visible, static fn (array $left, array $right): int => strcmp(
        (string) ($right['createdAt'] ?? ''),
        (string) ($left['createdAt'] ?? '')
    ));
    return $visible;
}

/** @param array<string, mixed> $campaign
 *  @param string[] $roles
 */
function requireCampaignVisibility(array $campaign, int $userId, array $roles): void
{
    if (
        !(in_array('coordinator', $roles, true) && (int) ($campaign['creatorId'] ?? 0) === $userId)
        && !(in_array('approver', $roles, true) && ($campaign['status'] ?? '') !== 'draft')
    ) {
        throw new CampaignValidationException('The selected campaign is not available to this role.');
    }
}

/** @param array<int, array<string, mixed>> $campaigns
 *  @param string[] $roles
 */
function renderCampaignDashboard(
    array $campaigns,
    int $userId,
    array $roles,
    string $environment,
    string $crmDraftUrl,
    string $crmLaunchUrl
): never {
    $flash = (string) ($_SESSION['campaign_flash'] ?? '');
    $flashError = (string) ($_SESSION['campaign_flash_error'] ?? '');
    unset($_SESSION['campaign_flash'], $_SESSION['campaign_flash_error']);
    $csrf = (string) ($_SESSION['campaign_csrf'] ?? '');

    campaignPageStart('Communication campaigns');
    echo '<header class="campaign-header"><div><div class="eyebrow">ISKCON of Round Rock · Private staff area</div>';
    echo '<h1>Communication campaigns</h1><p>Draft, separately approve, and export consent-checked audiences. Messages are not sent here.</p></div>';
    echo '<div class="header-actions">';
    if (in_array('coordinator', $roles, true)) {
        echo '<a class="button" href="' . h($crmDraftUrl) . '">Prepare new campaign</a>';
    }
    echo '<a class="button button--quiet" href="' . h($crmLaunchUrl) . '">ChurchCRM</a>';
    echo '<form method="post" action="/admin/logout"><input type="hidden" name="_csrf" value="' . h($csrf) . '"><button class="button button--quiet" type="submit">Sign out</button></form></div></header>';
    if ($environment !== 'production') {
        echo '<div class="notice"><strong>Local demonstration:</strong> use fictional contacts and messages only.</div>';
    }
    if ($flash !== '') {
        echo '<div class="flash flash--success" role="status">' . h($flash) . '</div>';
    }
    if ($flashError !== '') {
        echo '<div class="flash flash--error" role="alert">' . h($flashError) . '</div>';
    }
    echo '<div class="role-line">Signed in as ChurchCRM user #' . h((string) $userId) . ' · ' . h(implode(' + ', $roles)) . '</div>';
    if ($campaigns === []) {
        echo '<section class="empty"><h2>No visible campaigns</h2><p>Coordinators can prepare one from ChurchCRM. Approvers will see submitted drafts here.</p></section>';
    } else {
        echo '<div class="campaign-grid">';
        foreach ($campaigns as $campaign) {
            echo '<a class="campaign-card" href="/admin/campaigns/' . h((string) $campaign['id']) . '">';
            echo '<span class="status status--' . h((string) $campaign['status']) . '">' . h(ucfirst((string) $campaign['status'])) . '</span>';
            echo '<h2>' . h((string) $campaign['title']) . '</h2>';
            echo '<p>' . h(ucfirst((string) $campaign['channel'])) . ' · ' . h((string) $campaign['recipientCount']) . ' recipients · creator #' . h((string) $campaign['creatorId']) . '</p>';
            echo '<small>' . h(formatCampaignDate((string) $campaign['createdAt'])) . '</small></a>';
        }
        echo '</div>';
    }
    campaignPageEnd();
}

/** @param array<string, mixed> $campaign
 *  @param string[] $roles
 */
function renderCampaignDetail(
    array $campaign,
    int $userId,
    array $roles,
    string $csrf,
    string $environment,
    string $crmExportUrl,
    string $crmLaunchUrl,
    string $campaignKey
): never {
    $flash = (string) ($_SESSION['campaign_flash'] ?? '');
    $flashError = (string) ($_SESSION['campaign_flash_error'] ?? '');
    unset($_SESSION['campaign_flash'], $_SESSION['campaign_flash_error']);
    campaignPageStart((string) $campaign['title']);
    echo '<p><a href="/admin/campaigns">← All campaigns</a></p>';
    echo '<div class="detail-heading"><div><span class="status status--' . h((string) $campaign['status']) . '">' . h(ucfirst((string) $campaign['status'])) . '</span>';
    echo '<h1>' . h((string) $campaign['title']) . '</h1></div><a class="button button--quiet" href="' . h($crmLaunchUrl) . '">ChurchCRM</a></div>';
    if ($environment !== 'production') {
        echo '<div class="notice"><strong>Local demonstration:</strong> this is not a real communication.</div>';
    }
    if ($flash !== '') {
        echo '<div class="flash flash--success" role="status">' . h($flash) . '</div>';
    }
    if ($flashError !== '') {
        echo '<div class="flash flash--error" role="alert">' . h($flashError) . '</div>';
    }
    echo '<dl class="facts"><div><dt>Channel</dt><dd>' . h(ucfirst((string) $campaign['channel'])) . '</dd></div>';
    echo '<div><dt>Interest</dt><dd>' . h((string) $campaign['interest']) . '</dd></div>';
    echo '<div><dt>Approved recipient snapshot</dt><dd>' . h((string) $campaign['recipientCount']) . '</dd></div>';
    echo '<div><dt>Creator</dt><dd>ChurchCRM user #' . h((string) $campaign['creatorId']) . '</dd></div></dl>';
    echo '<section class="message"><h2>Exact plain-text message</h2><div>' . nl2br(h((string) $campaign['message'])) . '</div></section>';
    echo '<section><h2>Audit status</h2><ul class="audit"><li>Draft created ' . h(formatCampaignDate((string) $campaign['createdAt'])) . ' by user #' . h((string) $campaign['creatorId']) . '</li>';
    if (!empty($campaign['submittedAt'])) {
        echo '<li>Submitted ' . h(formatCampaignDate((string) $campaign['submittedAt'])) . '</li>';
    }
    if (!empty($campaign['decidedAt'])) {
        echo '<li>' . h(ucfirst((string) $campaign['status'])) . ' ' . h(formatCampaignDate((string) $campaign['decidedAt'])) . ' by user #' . h((string) $campaign['approverId']) . '</li>';
    }
    echo '</ul></section>';

    if ($campaign['status'] === 'draft' && (int) $campaign['creatorId'] === $userId && in_array('coordinator', $roles, true)) {
        echo '<form class="action-panel" method="post" action="/admin/campaigns/' . h((string) $campaign['id']) . '/submit">';
        echo '<input type="hidden" name="_csrf" value="' . h($csrf) . '"><h2>Ready for another person to review?</h2>';
        echo '<p>The message becomes immutable once submitted.</p><button class="button" type="submit">Submit for approval</button></form>';
    }
    if ($campaign['status'] === 'submitted' && in_array('approver', $roles, true)) {
        if ((int) $campaign['creatorId'] === $userId) {
            echo '<div class="notice"><strong>Separation required:</strong> you created this campaign, so another nominated approver must decide it.</div>';
        } else {
            echo '<form class="action-panel" method="post" action="/admin/campaigns/' . h((string) $campaign['id']) . '/decision">';
            echo '<input type="hidden" name="_csrf" value="' . h($csrf) . '"><h2>Approver decision</h2>';
            echo '<label>Decision<select name="decision" required><option value="">Select</option><option value="approved">Approve exact message and audience snapshot</option><option value="rejected">Reject</option></select></label>';
            echo '<label>Decision note<textarea name="note" maxlength="500" placeholder="Reason, correction, or sending condition"></textarea></label>';
            echo '<button class="button" type="submit">Record decision</button></form>';
        }
    }
    if (in_array($campaign['status'], ['approved', 'rejected'], true)) {
        echo '<section class="decision"><h2>Decision note</h2><p>' . h((string) ($campaign['decisionNote'] ?: 'No note recorded.')) . '</p></section>';
    }
    if ($campaign['status'] === 'approved' && (int) $campaign['creatorId'] === $userId && in_array('coordinator', $roles, true)) {
        $assertion = createApprovedExportClaims($campaign, $userId, $campaignKey);
        echo '<form class="action-panel" method="post" action="' . h($crmExportUrl) . '">';
        echo '<input type="hidden" name="assertion" value="' . h($assertion) . '"><h2>Export approved audience</h2>';
        echo '<p>ChurchCRM will rebuild the audience now. If any contact, consent, suppression, family status, or interest changed after approval, export will stop.</p>';
        echo '<button class="button" type="submit">Run fresh consent check &amp; export CSV</button></form>';
    }
    campaignPageEnd();
}

function renderCampaignAccessMessage(int $status, string $title, string $message, string $crmLaunchUrl): never
{
    http_response_code($status);
    campaignPageStart($title);
    echo '<section class="empty"><h1>' . h($title) . '</h1><p>' . h($message) . '</p>';
    echo '<p><a class="button" href="' . h($crmLaunchUrl) . '">Return to ChurchCRM</a></p></section>';
    campaignPageEnd();
}

function campaignPageStart(string $title): void
{
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<title>' . h($title) . ' | ISKCON of Round Rock</title><link rel="stylesheet" href="/assets/campaigns.css"></head><body><main class="shell">';
}

function campaignPageEnd(): never
{
    echo '</main></body></html>';
    exit;
}

function h(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function formatCampaignDate(string $value): string
{
    $timestamp = strtotime($value);
    return $timestamp === false ? 'Unknown time' : gmdate('Y-m-d H:i', $timestamp) . ' UTC';
}

function safeCampaignUrl(string $configured, bool $isProduction, string $fallback): string
{
    $url = trim($configured);
    if ($url === '' && !$isProduction) {
        $url = $fallback;
    }
    $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
    if (
        filter_var($url, FILTER_VALIDATE_URL) === false
        || !in_array($scheme, ['http', 'https'], true)
        || ($isProduction && $scheme !== 'https')
    ) {
        throw new RuntimeException('A trusted ChurchCRM campaign URL is not configured.');
    }
    return $url;
}

function campaignOrigin(string $url): string
{
    $origin = (string) parse_url($url, PHP_URL_SCHEME) . '://' . (string) parse_url($url, PHP_URL_HOST);
    $port = parse_url($url, PHP_URL_PORT);
    return is_int($port) ? $origin . ':' . $port : $origin;
}
