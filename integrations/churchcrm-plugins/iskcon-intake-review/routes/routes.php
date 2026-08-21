<?php

declare(strict_types=1);

use ChurchCRM\Plugins\IskconIntakeReview\IskconIntakeReviewPlugin;
use ChurchCRM\Utils\CSRFUtils;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

$plugin = IskconIntakeReviewPlugin::getInstance();
if ($plugin === null) {
    return;
}

$escape = static fn (mixed $value): string => htmlspecialchars(
    (string) $value,
    ENT_QUOTES | ENT_SUBSTITUTE,
    'UTF-8'
);
$originForUrl = static function (string $url): string {
    $origin = (string) parse_url($url, PHP_URL_SCHEME) . '://' . (string) parse_url($url, PHP_URL_HOST);
    $port = parse_url($url, PHP_URL_PORT);
    return is_int($port) ? $origin . ':' . $port : $origin;
};
$safeImportErrorMessage = static function (Throwable $error, string $fallback): string {
    $message = $error->getMessage();
    foreach ([
        'The current user cannot import contact intake records.',
        'The approved-contact handoff',
        'The approved contact contains',
        'The confirmation form expired.',
        'The import confirmation is invalid.',
        'The import confirmation expired.',
        'The contact now matches an existing ChurchCRM person.',
        'The existing-person match changed.',
        'The duplicate check changed.',
    ] as $safePrefix) {
        if (str_starts_with($message, $safePrefix)) {
            return $message;
        }
    }
    return $fallback;
};
$renderImportPage = static function (
    Response $response,
    int $status,
    string $title,
    string $body,
    string $formAction = "'self'"
): Response {
    $response->getBody()->write('<!doctype html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</title>'
        . '</head><body><main>' . $body . '</main></body></html>');
    return $response
        ->withStatus($status)
        ->withHeader('Content-Type', 'text/html; charset=utf-8')
        ->withHeader('Cache-Control', 'no-store')
        ->withHeader('Referrer-Policy', 'no-referrer')
        ->withHeader(
            'Content-Security-Policy',
            "default-src 'none'; base-uri 'none'; form-action {$formAction}; frame-ancestors 'none'"
        );
};

$app->get('/iskcon-intake-review/launch', function (Request $request, Response $response) use ($plugin): Response {
    if (!$plugin->canCurrentUserReview()) {
        $response->getBody()->write('<!doctype html><title>Access denied</title><h1>Access denied</h1><p>Your ChurchCRM account has not been nominated to review contact intake.</p>');
        return $response
            ->withStatus(403)
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store');
    }

    $endpoint = $plugin->getReviewEndpoint();
    $assertion = $plugin->createReviewAssertion();
    $nonce = base64_encode(random_bytes(18));
    $escape = static fn (string $value): string => htmlspecialchars(
        $value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
    $html = '<!doctype html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>Opening contact intake</title></head><body>'
        . '<main><h1>Opening contact intake</h1><p>Your nominated staff access is being verified.</p>'
        . '<form id="review-launch" method="post" action="' . $escape($endpoint) . '">'
        . '<input type="hidden" name="assertion" value="' . $escape($assertion) . '">'
        . '<button type="submit">Continue</button></form></main>'
        . '<script nonce="' . $escape($nonce) . '">document.getElementById("review-launch").submit();</script>'
        . '</body></html>';
    $response->getBody()->write($html);

    $formOrigin = (string) parse_url($endpoint, PHP_URL_SCHEME) . '://'
        . (string) parse_url($endpoint, PHP_URL_HOST);
    $port = parse_url($endpoint, PHP_URL_PORT);
    if (is_int($port)) {
        $formOrigin .= ':' . $port;
    }

    return $response
        ->withHeader('Content-Type', 'text/html; charset=utf-8')
        ->withHeader('Cache-Control', 'no-store')
        ->withHeader('Referrer-Policy', 'no-referrer')
        ->withHeader('Content-Security-Policy', "default-src 'none'; base-uri 'none'; form-action {$formOrigin}; script-src 'nonce-{$nonce}'; frame-ancestors 'none'");
});

$app->post('/iskcon-intake-review/import/preview', function (Request $request, Response $response) use (
    $plugin,
    $escape,
    $renderImportPage,
    $safeImportErrorMessage
): Response {
    if (!$plugin->canCurrentUserImport()) {
        return $renderImportPage(
            $response,
            403,
            'Import access denied',
            '<h1>Import access denied</h1><p>Your nominated account also needs permission to add ChurchCRM records.</p>'
        );
    }

    try {
        $body = $request->getParsedBody();
        $assertion = is_array($body) ? (string) ($body['assertion'] ?? '') : '';
        $claims = $plugin->verifyContactImportAssertion($assertion);
        $plan = $plugin->planContactImport($claims);
        $nonce = (string) $claims['jti'];

        $pending = is_array($_SESSION['iskcon_contact_imports'] ?? null)
            ? $_SESSION['iskcon_contact_imports']
            : [];
        foreach ($pending as $key => $candidate) {
            if (!is_array($candidate) || (int) ($candidate['exp'] ?? 0) < time()) {
                unset($pending[$key]);
            }
        }
        $pending[$nonce] = $claims;
        $_SESSION['iskcon_contact_imports'] = array_slice($pending, -10, null, true);

        $contact = $claims['contact'];
        $fullName = trim((string) $contact['firstName'] . ' ' . (string) $contact['lastName']);
        $content = '<p><a href="' . $escape($plugin->getReviewDashboardUrl()) . '">← Return to contact intake</a></p>'
            . '<h1>Check before adding this contact</h1>'
            . '<p>ChurchCRM checked the approved email address and mobile phone against its current people.</p>'
            . '<dl><dt>Name</dt><dd>' . $escape($fullName) . '</dd>'
            . '<dt>Email</dt><dd>' . $escape($contact['email'] ?: 'Not provided') . '</dd>'
            . '<dt>Mobile phone</dt><dd>' . $escape($contact['mobilePhone'] ?: 'Not provided') . '</dd></dl>';

        if ($plan['action'] === 'conflict') {
            $content .= '<h2>Import stopped: conflicting matches</h2>'
                . '<p>The email address and phone lead to more than one ChurchCRM person. No record was changed.</p><ul>';
            foreach ($plan['matches'] as $match) {
                $content .= '<li><a href="/v2/user/' . $escape($match['id']) . '">Person #'
                    . $escape($match['id']) . ': ' . $escape($match['name']) . '</a> — matched by '
                    . $escape($match['matchedBy']) . '</li>';
            }
            $content .= '</ul><p>Resolve the duplicate records in ChurchCRM, then run the check again.</p>';
            return $renderImportPage($response, 409, 'Conflicting ChurchCRM matches', $content);
        }

        $csrf = CSRFUtils::generateToken('iskcon-approved-contact-import');
        $content .= '<form method="post" action="/plugins/iskcon-intake-review/import/confirm">'
            . '<input type="hidden" name="csrf_token" value="' . $escape($csrf) . '">'
            . '<input type="hidden" name="jti" value="' . $escape($nonce) . '">';
        if ($plan['action'] === 'create') {
            $content .= '<h2>No matching person was found</h2>'
                . '<p>Confirming will create one unaffiliated ChurchCRM person and preserve the contact sources and communication choices.</p>'
                . '<input type="hidden" name="action" value="create">'
                . '<button type="submit">Create ChurchCRM person</button>';
        } else {
            $match = $plan['matches'][0];
            $nameWarning = $match['sameName']
                ? ''
                : '<p><strong>Name warning:</strong> the submitted name differs from the existing person. Linking will not overwrite it.</p>';
            $content .= '<h2>An existing person matches by ' . $escape($match['matchedBy']) . '</h2>'
                . '<p><a href="/v2/user/' . $escape($match['id']) . '">Person #' . $escape($match['id'])
                . ': ' . $escape($match['name']) . '</a></p>' . $nameWarning
                . '<p>Confirming links the submission to this person without changing the existing CRM record.</p>'
                . '<input type="hidden" name="action" value="link_existing">'
                . '<input type="hidden" name="personId" value="' . $escape($match['id']) . '">'
                . '<button type="submit">Link without overwriting</button>';
        }
        $content .= '</form>';
        return $renderImportPage($response, 200, 'Preview approved contact import', $content);
    } catch (Throwable $error) {
        error_log('Approved contact import preview failed: ' . $error->getMessage());
        return $renderImportPage(
            $response,
            400,
            'Contact import could not be previewed',
            '<h1>Contact import could not be previewed</h1><p>'
                . $escape($safeImportErrorMessage($error, 'ChurchCRM could not complete the duplicate check.')) . '</p>'
                . '<p><a href="' . $escape($plugin->getReviewDashboardUrl()) . '">Return to contact intake</a></p>'
        );
    }
});

$app->post('/iskcon-intake-review/import/confirm', function (Request $request, Response $response) use (
    $plugin,
    $escape,
    $originForUrl,
    $renderImportPage,
    $safeImportErrorMessage
): Response {
    if (!$plugin->canCurrentUserImport()) {
        return $renderImportPage($response, 403, 'Import access denied', '<h1>Import access denied</h1>');
    }

    try {
        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];
        if (!CSRFUtils::validateToken((string) ($body['csrf_token'] ?? ''), 'iskcon-approved-contact-import')) {
            throw new RuntimeException('The confirmation form expired. Preview the contact again.');
        }
        $nonce = (string) ($body['jti'] ?? '');
        if (preg_match('/^[a-f0-9]{32}$/', $nonce) !== 1) {
            throw new RuntimeException('The import confirmation is invalid.');
        }
        $pending = is_array($_SESSION['iskcon_contact_imports'] ?? null)
            ? $_SESSION['iskcon_contact_imports']
            : [];
        $claims = is_array($pending[$nonce] ?? null) ? $pending[$nonce] : null;
        if ($claims === null || (int) ($claims['exp'] ?? 0) < time()) {
            unset($pending[$nonce]);
            $_SESSION['iskcon_contact_imports'] = $pending;
            throw new RuntimeException('The import confirmation expired. Preview the contact again.');
        }

        $plan = $plugin->planContactImport($claims);
        $action = (string) ($body['action'] ?? '');
        if ($action === 'create' && $plan['action'] === 'create') {
            $personId = $plugin->createApprovedContact($claims);
            $outcome = 'created';
        } elseif ($action === 'link_existing' && $plan['action'] === 'link_existing') {
            $personId = filter_var($body['personId'] ?? null, FILTER_VALIDATE_INT);
            $matchedPersonId = (int) $plan['matches'][0]['id'];
            if (!is_int($personId) || $personId !== $matchedPersonId) {
                throw new RuntimeException('The existing-person match changed. Preview the contact again.');
            }
            $outcome = 'linked_existing';
        } else {
            throw new RuntimeException('The duplicate check changed. Preview the contact again before confirming.');
        }

        unset($pending[$nonce]);
        $_SESSION['iskcon_contact_imports'] = $pending;
        $receipt = $plugin->createImportReceiptAssertion(
            (string) $claims['submissionId'],
            $personId,
            $outcome
        );
        $endpoint = $plugin->getImportReceiptEndpoint();
        $scriptNonce = base64_encode(random_bytes(18));
        $content = '<h1>Contact saved</h1><p>ChurchCRM person #' . $escape($personId)
            . ' is now linked to the approved contact intake record.</p>'
            . '<form id="import-receipt" method="post" action="' . $escape($endpoint) . '">'
            . '<input type="hidden" name="receipt" value="' . $escape($receipt) . '">'
            . '<button type="submit">Return to contact intake</button></form>'
            . '<script nonce="' . $escape($scriptNonce) . '">document.getElementById("import-receipt").submit();</script>';
        $result = $renderImportPage(
            $response,
            200,
            'Contact saved',
            $content,
            $originForUrl($endpoint)
        );
        return $result->withHeader(
            'Content-Security-Policy',
            "default-src 'none'; base-uri 'none'; form-action " . $originForUrl($endpoint)
                . "; script-src 'nonce-{$scriptNonce}'; frame-ancestors 'none'"
        );
    } catch (Throwable $error) {
        error_log('Approved contact import confirmation failed: ' . $error->getMessage());
        return $renderImportPage(
            $response,
            409,
            'Contact was not imported',
            '<h1>Contact was not imported</h1><p>'
                . $escape($safeImportErrorMessage($error, 'ChurchCRM could not save this contact. No further action was taken.')) . '</p>'
                . '<p><a href="' . $escape($plugin->getReviewDashboardUrl()) . '">Return to contact intake</a></p>'
        );
    }
});
