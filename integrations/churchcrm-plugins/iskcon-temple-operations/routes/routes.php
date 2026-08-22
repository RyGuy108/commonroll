<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Plugins\IskconTempleOperations\IskconTempleOperationsPlugin;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\LoggerUtils;
use ChurchCRM\view\PageHeader;
use Iskcon\TempleOperations\JsonlOperationsStore;
use Iskcon\TempleOperations\OperationsValidationException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\PhpRenderer;

use function Iskcon\TempleOperations\buildRecord;
use function Iskcon\TempleOperations\canManageKind;
use function Iskcon\TempleOperations\recordDefinitions;
use function Iskcon\TempleOperations\renderMemberBody;
use function Iskcon\TempleOperations\respondToFamilyLinkRequest;
use function Iskcon\TempleOperations\renderStaffBody;
use function Iskcon\TempleOperations\updateRecord;
use function Iskcon\TempleOperations\websiteStarterTemplates;

$plugin = IskconTempleOperationsPlugin::getInstance();
if ($plugin === null) {
    return;
}

$libraryPath = $plugin->operationsLibraryPath();
if ($libraryPath !== null) {
    require_once $libraryPath . '/TempleOperations.php';
    require_once $libraryPath . '/Templates.php';
}

$csrfFormId = 'iskcon-temple-operations';
$memberCsrfFormId = 'iskcon-temple-member';
$staffPath = SystemURLs::getRootPath() . '/plugins/iskcon-temple-operations/staff';
$memberPath = SystemURLs::getRootPath() . '/plugins/iskcon-temple-operations/member';
$publicUrl = $plugin->isConfigured() ? $plugin->publicOperationsUrl() : '#';

$store = static function () use ($plugin): JsonlOperationsStore {
    return new JsonlOperationsStore($plugin->operationsStoragePath());
};
$takeFlash = static function (): ?string {
    $message = is_string($_SESSION['iskcon_operations_flash'] ?? null)
        ? $_SESSION['iskcon_operations_flash']
        : null;
    unset($_SESSION['iskcon_operations_flash']);
    return $message;
};
$setFlash = static function (string $message): void {
    $_SESSION['iskcon_operations_flash'] = $message;
};
$redirect = static function (Response $response, string $location): Response {
    return $response->withStatus(303)->withHeader('Location', $location);
};
$secureResponse = static function (Response $response, int $status = 200): Response {
    return $response->withStatus($status)
        ->withHeader('Cache-Control', 'no-store')
        ->withHeader('Pragma', 'no-cache')
        ->withHeader('Referrer-Policy', 'no-referrer')
        ->withHeader('X-Content-Type-Options', 'nosniff');
};
$renderPage = static function (
    Response $response,
    string $title,
    string $subtitle,
    string $content,
    int $status = 200,
    array $buttons = []
) use ($secureResponse): Response {
    $renderer = new PhpRenderer(dirname(__DIR__) . '/views');
    $rendered = $renderer->render($response, 'workspace.php', [
        'sPageTitle' => $title,
        'sPageSubtitle' => $subtitle,
        'aBreadcrumbs' => PageHeader::breadcrumbs([
            ['Temple Operations'],
        ]),
        'sPageHeaderButtons' => PageHeader::buttons($buttons),
        'content' => $content,
    ]);
    return $secureResponse($rendered, $status);
};
$renderUnavailable = static function (Response $response, int $status, string $title, string $message) use ($renderPage): Response {
    $content = '<div class="iskcon-ops-workspace"><section class="notice error" role="alert"><h2>'
        . \ChurchCRM\Utils\InputUtils::escapeHTML($title) . '</h2><p>'
        . \ChurchCRM\Utils\InputUtils::escapeHTML($message) . '</p></section></div>';
    return $renderPage($response, $title, 'ISKCON of Round Rock', $content, $status);
};
$staffRoutes = static fn (): array => [
    'member' => $memberPath,
    'public' => $publicUrl,
    'create' => $staffPath . '/records',
    'update' => $staffPath . '/records/update',
    'templates' => $staffPath . '/templates',
    'finance' => [
        'Finance dashboard' => SystemURLs::getRootPath() . '/finance/',
        'Record contribution' => SystemURLs::getRootPath() . '/finance/pledge/new?type=Payment',
        'Seva pledges' => SystemURLs::getRootPath() . '/finance/pledge/dashboard',
        'Seva funds' => SystemURLs::getRootPath() . '/finance/funds',
        'Deposits' => SystemURLs::getRootPath() . '/finance/deposit/search',
        'Financial reports' => SystemURLs::getRootPath() . '/finance/reports',
    ],
];
$staffButtons = static fn (): array => [
    ['label' => 'Public temple page', 'url' => $publicUrl, 'icon' => 'fa-arrow-up-right-from-square', 'adminOnly' => false],
    ['label' => 'Seva Contributions', 'url' => '/finance/', 'icon' => 'fa-hand-holding-dollar', 'adminOnly' => false],
    ['label' => 'My temple', 'url' => '/plugins/iskcon-temple-operations/member', 'icon' => 'fa-hands-praying', 'adminOnly' => false],
];
$renderStaff = static function (
    Response $response,
    JsonlOperationsStore $operationsStore,
    ?string $notice = null,
    ?array $errors = null,
    int $status = 200
) use ($plugin, $csrfFormId, $renderPage, $staffRoutes, $staffButtons): Response {
    $identity = $plugin->currentIdentity();
    $content = renderStaffBody(
        $operationsStore->all(),
        $identity,
        CSRFUtils::generateToken($csrfFormId),
        $notice,
        $errors,
        $staffRoutes()
    );
    return $renderPage(
        $response,
        'Temple Operations',
        'Programs, seva, inquiries, campaigns, publishing, and follow-up',
        $content,
        $status,
        $staffButtons()
    );
};
$memberRoutes = static fn (): array => [
    'familyCreate' => $memberPath . '/family/invitations',
    'familyRespond' => $memberPath . '/family/respond',
];
$renderMember = static function (
    Response $response,
    JsonlOperationsStore $operationsStore,
    ?string $notice = null,
    ?array $errors = null,
    int $status = 200
) use ($plugin, $publicUrl, $memberCsrfFormId, $renderPage, $memberRoutes): Response {
    $content = renderMemberBody(
        $operationsStore->all(),
        $plugin->currentIdentity(),
        $publicUrl,
        CSRFUtils::generateToken($memberCsrfFormId),
        $notice,
        $errors,
        $memberRoutes()
    );
    return $renderPage(
        $response,
        'My temple',
        'Your household, class updates, registrations, seva, and contributions',
        $content,
        $status,
        [['label' => 'Public temple page', 'url' => $publicUrl, 'icon' => 'fa-arrow-up-right-from-square', 'adminOnly' => false]]
    );
};

$app->get('/iskcon-temple-operations/staff', function (Request $request, Response $response) use (
    $plugin,
    $libraryPath,
    $store,
    $takeFlash,
    $renderStaff,
    $renderUnavailable
): Response {
    if ($libraryPath === null) {
        return $renderUnavailable($response, 503, 'Temple Operations unavailable', 'The operations library is not installed.');
    }
    if (!$plugin->canCurrentUserUseStaffPortal()) {
        return $renderUnavailable($response, 403, 'Nominated access required', 'Your CRM account has not been nominated for a Temple Operations access group.');
    }
    try {
        return $renderStaff($response, $store(), $takeFlash());
    } catch (Throwable $error) {
        LoggerUtils::getAppLogger()->error('Temple Operations workspace failed', [
            'plugin' => $plugin->getId(),
            'exception' => $error->getMessage(),
        ]);
        return $renderUnavailable($response, 503, 'Temple Operations unavailable', 'No operational data was changed. Please try again later.');
    }
});

$app->get('/iskcon-temple-operations/member', function (Request $request, Response $response) use (
    $plugin,
    $libraryPath,
    $store,
    $publicUrl,
    $takeFlash,
    $renderMember,
    $renderUnavailable
): Response {
    if ($libraryPath === null) {
        return $renderUnavailable($response, 503, 'Member portal unavailable', 'The operations library is not installed.');
    }
    if (!$plugin->canCurrentUserUseMemberPortal()) {
        return $renderUnavailable($response, 403, 'Member access unavailable', 'Your account cannot open the member portal from this CRM session.');
    }
    try {
        return $renderMember($response, $store(), $takeFlash());
    } catch (Throwable $error) {
        LoggerUtils::getAppLogger()->error('Temple member workspace failed', [
            'plugin' => $plugin->getId(),
            'exception' => $error->getMessage(),
        ]);
        return $renderUnavailable($response, 503, 'Member portal unavailable', 'Please try again later.');
    }
});

$app->post('/iskcon-temple-operations/member/family/invitations', function (Request $request, Response $response) use (
    $plugin,
    $store,
    $memberCsrfFormId,
    $setFlash,
    $redirect,
    $memberPath,
    $renderMember,
    $renderUnavailable
): Response {
    if (!$plugin->canCurrentUserUseMemberPortal()) {
        return $renderUnavailable($response, 403, 'Member access unavailable', 'Your CRM account cannot create a household request.');
    }
    $body = is_array($request->getParsedBody()) ? $request->getParsedBody() : [];
    $operationsStore = $store();
    if (!CSRFUtils::validateToken((string) ($body['csrf_token'] ?? ''), $memberCsrfFormId)) {
        return $renderMember($response, $operationsStore, null, ['security' => 'The form expired. Reload My temple and try again.'], 403);
    }
    if (!$plugin->allowCurrentMemberAction('family-create', 6, 86400)) {
        return $renderMember($response, $operationsStore, null, ['rate' => 'Too many household invitations were attempted today. Please contact the temple if help is needed.'], 429);
    }
    $identity = $plugin->currentIdentity();
    try {
        $requesterEmail = \Iskcon\TempleOperations\normalizeEmail($identity['email'] ?? '');
        $inviteeEmail = \Iskcon\TempleOperations\normalizeEmail($body['inviteeEmail'] ?? '');
        if ($requesterEmail === null || $requesterEmail === '' || $inviteeEmail === null || $inviteeEmail === '') {
            throw new OperationsValidationException(['email' => 'Both member accounts need valid email addresses.']);
        }
        foreach ($operationsStore->all('family_link_request') as $existing) {
            $data = is_array($existing['data'] ?? null) ? $existing['data'] : [];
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
            'relationship' => $body['relationship'] ?? '',
            'note' => $body['note'] ?? '',
            'adultAccountConfirmed' => $body['adultAccountConfirmed'] ?? '',
            'respondedAt' => '',
            'staffNotes' => '',
            'status' => 'pending_member',
        ], (string) $identity['sub'], 'member');
        $operationsStore->save($record, 'created');
        $setFlash('The household invitation is ready. The other adult member must sign in and accept it before staff can review the connection.');
        return $redirect($response, $memberPath);
    } catch (OperationsValidationException $error) {
        return $renderMember($response, $operationsStore, null, $error->errors, 422);
    } catch (Throwable $error) {
        LoggerUtils::getAppLogger()->error('Temple member household invitation failed', [
            'plugin' => $plugin->getId(),
            'exception' => $error->getMessage(),
        ]);
        return $renderMember($response, $operationsStore, null, ['save' => 'The household invitation could not be saved. No partial change was made.'], 500);
    }
});

$app->post('/iskcon-temple-operations/member/family/respond', function (Request $request, Response $response) use (
    $plugin,
    $store,
    $memberCsrfFormId,
    $setFlash,
    $redirect,
    $memberPath,
    $renderMember,
    $renderUnavailable
): Response {
    if (!$plugin->canCurrentUserUseMemberPortal()) {
        return $renderUnavailable($response, 403, 'Member access unavailable', 'Your CRM account cannot respond to this household request.');
    }
    $body = is_array($request->getParsedBody()) ? $request->getParsedBody() : [];
    $operationsStore = $store();
    if (!CSRFUtils::validateToken((string) ($body['csrf_token'] ?? ''), $memberCsrfFormId)) {
        return $renderMember($response, $operationsStore, null, ['security' => 'The form expired. Reload My temple and try again.'], 403);
    }
    if (!$plugin->allowCurrentMemberAction('family-respond', 12, 86400)) {
        return $renderMember($response, $operationsStore, null, ['rate' => 'Too many household responses were attempted today. Please contact the temple if help is needed.'], 429);
    }
    $id = is_string($body['id'] ?? null) ? strtolower($body['id']) : '';
    $existing = preg_match('/^[a-f0-9-]{36}$/', $id) === 1 ? $operationsStore->find($id) : null;
    try {
        if ($existing === null) {
            throw new OperationsValidationException(['request' => 'The household request was not found.']);
        }
        $decision = is_string($body['decision'] ?? null) ? $body['decision'] : '';
        $operationsStore->save(
            respondToFamilyLinkRequest($existing, $plugin->currentIdentity(), $decision),
            'updated'
        );
        $setFlash(match ($decision) {
            'accept' => 'You accepted the invitation. A nominated devotee-care coordinator must now review it.',
            'decline' => 'The household invitation was declined.',
            default => 'The household request was cancelled.',
        });
        return $redirect($response, $memberPath);
    } catch (OperationsValidationException $error) {
        return $renderMember($response, $operationsStore, null, $error->errors, 422);
    } catch (Throwable $error) {
        LoggerUtils::getAppLogger()->error('Temple member household response failed', [
            'plugin' => $plugin->getId(),
            'exception' => $error->getMessage(),
        ]);
        return $renderMember($response, $operationsStore, null, ['save' => 'The household response could not be saved.'], 500);
    }
});

$app->post('/iskcon-temple-operations/staff/records', function (Request $request, Response $response) use (
    $plugin,
    $store,
    $csrfFormId,
    $setFlash,
    $redirect,
    $staffPath,
    $renderStaff,
    $renderUnavailable
): Response {
    if (!$plugin->canCurrentUserUseStaffPortal()) {
        return $renderUnavailable($response, 403, 'Nominated access required', 'Your CRM account cannot create this record.');
    }
    $body = is_array($request->getParsedBody()) ? $request->getParsedBody() : [];
    if (!CSRFUtils::validateToken((string) ($body['csrf_token'] ?? ''), $csrfFormId)) {
        return $renderUnavailable($response, 403, 'Form expired', 'Reload Temple Operations and try again.');
    }
    $kind = is_string($body['kind'] ?? null) ? $body['kind'] : '';
    $identity = $plugin->currentIdentity();
    if (!canManageKind($identity['roles'], $kind)) {
        return $renderUnavailable($response, 403, 'Access denied', 'Your nominated role cannot create this record type.');
    }
    $operationsStore = $store();
    try {
        if ($kind === 'class_update') {
            $program = $operationsStore->find((string) ($body['programId'] ?? ''));
            if ($program === null || ($program['kind'] ?? '') !== 'program') {
                throw new OperationsValidationException(['programId' => 'Choose an existing class or program record ID.']);
            }
            $body['programTitle'] = (string) ($program['data']['title'] ?? 'Class program');
        }
        $record = buildRecord($kind, $body, (string) $identity['sub']);
        $operationsStore->save($record, 'created');
        $setFlash('The ' . strtolower((string) (recordDefinitions()[$kind]['label'] ?? 'record')) . ' was created.');
        return $redirect($response, $staffPath);
    } catch (OperationsValidationException $error) {
        return $renderStaff($response, $operationsStore, null, $error->errors, 422);
    } catch (Throwable $error) {
        LoggerUtils::getAppLogger()->error('Temple Operations record creation failed', [
            'plugin' => $plugin->getId(),
            'exception' => $error->getMessage(),
        ]);
        return $renderStaff($response, $operationsStore, null, ['save' => 'The record could not be saved. No partial change was made.'], 500);
    }
});

$app->post('/iskcon-temple-operations/staff/records/update', function (Request $request, Response $response) use (
    $plugin,
    $store,
    $csrfFormId,
    $setFlash,
    $redirect,
    $staffPath,
    $renderStaff,
    $renderUnavailable
): Response {
    if (!$plugin->canCurrentUserUseStaffPortal()) {
        return $renderUnavailable($response, 403, 'Nominated access required', 'Your CRM account cannot update this record.');
    }
    $body = is_array($request->getParsedBody()) ? $request->getParsedBody() : [];
    if (!CSRFUtils::validateToken((string) ($body['csrf_token'] ?? ''), $csrfFormId)) {
        return $renderUnavailable($response, 403, 'Form expired', 'Reload Temple Operations and try again.');
    }
    $id = is_string($body['id'] ?? null) ? strtolower($body['id']) : '';
    $operationsStore = $store();
    $existing = preg_match('/^[a-f0-9-]{36}$/', $id) === 1 ? $operationsStore->find($id) : null;
    if ($existing === null) {
        return $renderStaff($response, $operationsStore, null, ['record' => 'The selected record was not found.'], 404);
    }
    $identity = $plugin->currentIdentity();
    if (!canManageKind($identity['roles'], (string) $existing['kind'])) {
        return $renderUnavailable($response, 403, 'Access denied', 'Your nominated role cannot update this record.');
    }
    try {
        $operationsStore->save(updateRecord($existing, $body, (string) $identity['sub']), 'updated');
        $setFlash('The record was updated and the previous revision remains in the audit log.');
        return $redirect($response, $staffPath);
    } catch (OperationsValidationException $error) {
        return $renderStaff($response, $operationsStore, null, $error->errors, 422);
    } catch (Throwable $error) {
        LoggerUtils::getAppLogger()->error('Temple Operations record update failed', [
            'plugin' => $plugin->getId(),
            'exception' => $error->getMessage(),
        ]);
        return $renderStaff($response, $operationsStore, null, ['save' => 'The record could not be updated.'], 500);
    }
});

$app->post('/iskcon-temple-operations/staff/templates', function (Request $request, Response $response) use (
    $plugin,
    $store,
    $csrfFormId,
    $setFlash,
    $redirect,
    $staffPath,
    $renderUnavailable
): Response {
    $body = is_array($request->getParsedBody()) ? $request->getParsedBody() : [];
    $identity = $plugin->currentIdentity();
    if (
        !$plugin->canCurrentUserUseStaffPortal()
        || !in_array('admin', $identity['roles'], true)
        || !CSRFUtils::validateToken((string) ($body['csrf_token'] ?? ''), $csrfFormId)
    ) {
        return $renderUnavailable($response, 403, 'Operations administrator required', 'Your account cannot create the website starter drafts.');
    }
    $operationsStore = $store();
    $existingTitles = [];
    foreach ($operationsStore->all() as $record) {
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
        $operationsStore->save(
            buildRecord($template['kind'], $template['data'], (string) $identity['sub'], 'website-template'),
            'created'
        );
        $created++;
    }
    $setFlash($created === 0
        ? 'All website starter drafts already exist.'
        : $created . ' website starter draft(s) were created. Review every detail before publishing.');
    return $redirect($response, $staffPath);
});

foreach (['/iskcon-temple-operations/staff/launch' => $staffPath, '/iskcon-temple-operations/member/launch' => $memberPath] as $legacy => $current) {
    $app->get($legacy, static fn (Request $request, Response $response): Response => $response
        ->withStatus(303)
        ->withHeader('Location', $current));
}
