<?php

declare(strict_types=1);

use ChurchCRM\Plugins\IskconCommunications\AudienceBuilder;
use ChurchCRM\Plugins\IskconCommunications\AudienceConfigurationException;
use ChurchCRM\Plugins\IskconCommunications\CampaignApproval;
use ChurchCRM\Plugins\IskconCommunications\IskconCommunicationsPlugin;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\Utils\LoggerUtils;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

$plugin = IskconCommunicationsPlugin::getInstance();
if ($plugin === null) {
    return;
}

$escape = static fn (mixed $value): string => InputUtils::escapeHTML((string) $value);
$originForUrl = static function (string $url): string {
    $origin = (string) parse_url($url, PHP_URL_SCHEME) . '://' . (string) parse_url($url, PHP_URL_HOST);
    $port = parse_url($url, PHP_URL_PORT);
    return is_int($port) ? $origin . ':' . $port : $origin;
};
$renderPage = static function (Response $response, int $status, string $title, string $body): Response {
    $nonce = base64_encode(random_bytes(18));
    $escapedTitle = InputUtils::escapeHTML($title);
    $escapedNonce = InputUtils::escapeAttribute($nonce);
    $style = 'html{color-scheme:light}body{margin:0;background:#f5f1e8;color:#2b241d;font-family:system-ui,-apple-system,sans-serif}'
        . 'header{background:#722f37;color:#fff;padding:1rem 5vw}header a{color:#fff;text-decoration:none}'
        . 'main{max-width:1180px;margin:auto;padding:2rem 5vw 4rem}h1{margin:.25rem 0}h2{margin-top:2rem}'
        . '.lede{max-width:780px;color:#574b3e}.notice,.error{padding:1rem;border-radius:.55rem;margin:1rem 0}'
        . '.notice{background:#fff7da;border:1px solid #d2a833}.error{background:#ffe8e6;border:1px solid #b7473e}'
        . '.filters,.draft{display:flex;flex-wrap:wrap;gap:1rem;align-items:end;background:#fff;padding:1rem;border-radius:.7rem;box-shadow:0 2px 9px #2b241d18}'
        . '.draft{display:grid;align-items:stretch}.draft label{width:100%}label{display:grid;gap:.35rem;font-weight:650}'
        . 'select,input,textarea,button,.button{font:inherit;border-radius:.4rem;padding:.65rem .8rem}'
        . 'select,input,textarea{border:1px solid #8b8176;background:#fff}select{min-width:220px}textarea{min-height:10rem;resize:vertical}'
        . 'button,.button{border:0;background:#722f37;color:#fff;text-decoration:none;cursor:pointer;width:max-content}'
        . '.button.secondary{background:#5b5147}.cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(155px,1fr));gap:.8rem;margin:1.25rem 0}'
        . '.card{background:#fff;padding:1rem;border-radius:.6rem;border-left:4px solid #d2a833}.card strong{display:block;font-size:1.55rem}'
        . '.card span{font-size:.85rem;color:#665b50}table{width:100%;border-collapse:collapse;background:#fff;border-radius:.6rem;overflow:hidden}'
        . 'th,td{text-align:left;vertical-align:top;padding:.7rem;border-bottom:1px solid #e7e0d7}th{background:#eee5d6}'
        . 'td a{color:#722f37}.muted{color:#6d6256;font-size:.9rem}.actions{display:flex;gap:.7rem;flex-wrap:wrap;margin:1rem 0}'
        . '.readiness{display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:1rem}.readiness article{background:#fff;padding:1.2rem;border:1px solid #e7e0d7;border-radius:.7rem}'
        . '.status{display:inline-block;padding:.25rem .55rem;border-radius:999px;background:#eee5d6;color:#5b5147;font-size:.78rem;font-weight:750}.status.safe{background:#e3f1e8;color:#28543e}'
        . '.checklist{padding-left:1.25rem;line-height:1.7}.compact{max-width:680px}.compact input,.compact select{width:100%;box-sizing:border-box}'
        . '@media(max-width:720px){table{display:block;overflow-x:auto}.filters>*{width:100%}select{width:100%}}';
    $response->getBody()->write('<!doctype html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1"><title>' . $escapedTitle . '</title>'
        . '<style nonce="' . $escapedNonce . '">' . $style . '</style></head><body>'
        . '<header><a href="/v2/dashboard">ISKCON of Round Rock ChurchCRM</a></header><main>' . $body
        . '</main></body></html>');

    return $response
        ->withStatus($status)
        ->withHeader('Content-Type', 'text/html; charset=utf-8')
        ->withHeader('Cache-Control', 'no-store')
        ->withHeader('Pragma', 'no-cache')
        ->withHeader('Referrer-Policy', 'no-referrer')
        ->withHeader('X-Content-Type-Options', 'nosniff')
        ->withHeader(
            'Content-Security-Policy',
            "default-src 'none'; base-uri 'none'; form-action 'self'; style-src 'nonce-{$nonce}'; frame-ancestors 'none'"
        );
};
$renderHandoff = static function (
    Response $response,
    string $title,
    string $message,
    string $endpoint,
    string $assertion
) use ($escape, $originForUrl): Response {
    $nonce = base64_encode(random_bytes(18));
    $html = '<!doctype html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1"><title>' . $escape($title) . '</title>'
        . '</head><body><main><h1>' . $escape($title) . '</h1><p>' . $escape($message) . '</p>'
        . '<form id="campaign-handoff" method="post" action="' . $escape($endpoint) . '">'
        . '<input type="hidden" name="assertion" value="' . $escape($assertion) . '">'
        . '<button type="submit">Continue</button></form></main>'
        . '<script nonce="' . $escape($nonce) . '">document.getElementById("campaign-handoff").submit();</script>'
        . '</body></html>';
    $response->getBody()->write($html);
    return $response
        ->withHeader('Content-Type', 'text/html; charset=utf-8')
        ->withHeader('Cache-Control', 'no-store')
        ->withHeader('Referrer-Policy', 'no-referrer')
        ->withHeader('X-Content-Type-Options', 'nosniff')
        ->withHeader(
            'Content-Security-Policy',
            "default-src 'none'; base-uri 'none'; form-action " . $originForUrl($endpoint)
                . "; script-src 'nonce-{$nonce}'; frame-ancestors 'none'"
        );
};
$safeCell = static function (mixed $value): string {
    $cell = trim(is_scalar($value) ? (string) $value : '');
    return preg_match('/^\s*[=+\-@]/u', $cell) === 1 ? "'" . $cell : $cell;
};
$querySelection = static function (Request $request): array {
    $query = $request->getQueryParams();
    return [
        is_string($query['channel'] ?? null) ? strtolower($query['channel']) : 'email',
        is_string($query['interest'] ?? null) ? strtolower($query['interest']) : 'all',
    ];
};
$accessDeniedBody = '<h1>Access denied</h1><p>Your ChurchCRM account has not been nominated for this communication role.</p>';

$app->get('/iskcon-communications/campaigns/launch', function (Request $request, Response $response) use (
    $plugin,
    $renderHandoff,
    $renderPage,
    $accessDeniedBody
): Response {
    if (!$plugin->canCurrentUserAccessCampaigns()) {
        return $renderPage($response, 403, 'Campaign access denied', $accessDeniedBody);
    }
    try {
        return $renderHandoff(
            $response,
            'Opening communication campaigns',
            'Your nominated campaign role is being verified.',
            $plugin->getCampaignEndpoint(),
            $plugin->createCampaignAccessAssertion()
        );
    } catch (Throwable $error) {
        LoggerUtils::getAppLogger()->error('Communication campaign launch failed', [
            'plugin' => $plugin->getId(),
            'exception' => $error->getMessage(),
        ]);
        return $renderPage($response, 503, 'Campaign service unavailable', '<h1>Campaign service unavailable</h1><p class="error">No campaign data was changed. Please try again later.</p>');
    }
});

$app->get('/iskcon-communications/audiences', function (Request $request, Response $response) use (
    $plugin,
    $escape,
    $renderPage,
    $querySelection,
    $accessDeniedBody
): Response {
    if (!$plugin->canCurrentUserCoordinate()) {
        return $renderPage($response, 403, 'Communication audience access denied', $accessDeniedBody);
    }

    [$channel, $interest] = $querySelection($request);
    try {
        $audience = $plugin->buildAudience($channel, $interest);
    } catch (InvalidArgumentException $error) {
        return $renderPage($response, 400, 'Invalid audience selection', '<h1>Invalid audience selection</h1><p class="error">' . $escape($error->getMessage()) . '</p>');
    } catch (AudienceConfigurationException $error) {
        return $renderPage($response, 503, 'Communication audience unavailable', '<h1>Communication audience unavailable</h1><p class="error">' . $escape($error->getMessage()) . '</p><p>No contact data was exported.</p>');
    } catch (Throwable $error) {
        LoggerUtils::getAppLogger()->error('Communication audience could not be built', [
            'plugin' => $plugin->getId(),
            'exception' => $error->getMessage(),
        ]);
        return $renderPage($response, 503, 'Communication audience unavailable', '<h1>Communication audience unavailable</h1><p class="error">ChurchCRM could not prepare this audience.</p>');
    }

    $summary = $audience['summary'];
    $channelLabel = $channel === 'email' ? 'Email' : 'WhatsApp';
    $body = '<p><a href="/plugins/iskcon-communications/campaigns/launch">← Campaigns</a> · <a href="/plugins/iskcon-communications/delivery">Delivery safety center</a></p><h1>Prepare a campaign</h1>'
        . '<p class="lede">Select a consent-checked audience, write the exact message, and submit it for approval. This phase does not send anything.</p>'
        . '<div class="notice"><strong>Two-person checkpoint:</strong> a separately nominated approver must approve this exact message and audience before a private CSV can be created.</div>'
        . '<form class="filters" method="get" action="/plugins/iskcon-communications/audiences">'
        . '<label>Channel<select name="channel">';
    foreach (AudienceBuilder::CHANNELS as $channelOption) {
        $selected = $channelOption === $channel ? ' selected' : '';
        $label = $channelOption === 'email' ? 'Email' : 'WhatsApp';
        $body .= '<option value="' . $escape($channelOption) . '"' . $selected . '>' . $escape($label) . '</option>';
    }
    $body .= '</select></label><label>Interest<select name="interest">';
    foreach (AudienceBuilder::INTERESTS as $interestValue => $interestLabel) {
        $selected = $interestValue === $interest ? ' selected' : '';
        $body .= '<option value="' . $escape($interestValue) . '"' . $selected . '>' . $escape($interestLabel) . '</option>';
    }
    $body .= '</select></label><button type="submit">Build audience</button></form>'
        . '<div class="cards">'
        . '<div class="card"><strong>' . $escape($summary['eligibleRecipients']) . '</strong><span>eligible ' . strtolower($channelLabel) . ' recipients</span></div>'
        . '<div class="card"><strong>' . $escape($summary['representedPeople']) . '</strong><span>represented people</span></div>'
        . '<div class="card"><strong>' . $escape($summary['consentBlockedRecipients']) . '</strong><span>blocked by consent</span></div>'
        . '<div class="card"><strong>' . $escape($summary['missingContactPeople']) . '</strong><span>missing a valid contact</span></div>';
    if ($channel === 'email') {
        $body .= '<div class="card"><strong>' . $escape($summary['doNotEmailRecipients']) . '</strong><span>Do Not Email contact points</span></div>';
    }
    $body .= '<div class="card"><strong>' . $escape($summary['suppressedRecipients']) . '</strong><span>delivery suppressions enforced</span></div>';
    if ($interest !== 'all') {
        $body .= '<div class="card"><strong>' . $escape($summary['interestFilteredRecipients']) . '</strong><span>outside this interest</span></div>';
    }
    $body .= '<div class="card"><strong>' . $escape($summary['inactiveFamilyPeople']) . '</strong><span>inactive-family people excluded</span></div>'
        . '<div class="card"><strong>' . $escape($summary['duplicatesMerged']) . '</strong><span>eligible duplicate people merged</span></div></div>';

    if ($audience['recipients'] === []) {
        $body .= '<h2>No eligible recipients</h2><p>Review missing contact details and consent records in ChurchCRM; do not infer consent from an existing list.</p>';
    } else {
        $csrf = CSRFUtils::generateToken('iskcon-campaign-draft');
        $body .= '<h2>Exact message for approval</h2><form class="draft" method="post" action="/plugins/iskcon-communications/campaigns/new">'
            . '<input type="hidden" name="csrf_token" value="' . $escape($csrf) . '">'
            . '<input type="hidden" name="channel" value="' . $escape($channel) . '">'
            . '<input type="hidden" name="interest" value="' . $escape($interest) . '">'
            . '<label>Campaign title<input name="title" maxlength="160" required placeholder="Janmashtami volunteer reminder"></label>'
            . '<label>Plain-text message<textarea name="message" maxlength="4000" required placeholder="Write the exact message the approver should review."></textarea></label>'
            . '<button type="submit">Create approval draft</button></form>'
            . '<h2>Audience preview</h2><table><thead><tr><th>People</th><th>' . $escape($channelLabel) . '</th><th>Source</th><th>Recorded interests</th></tr></thead><tbody>';
        foreach (array_slice($audience['recipients'], 0, 200) as $recipient) {
            $profileLinks = [];
            foreach ($recipient['personIds'] as $personId) {
                $profileLinks[] = '<a href="/v2/user/' . $escape($personId) . '">Person #' . $escape($personId) . '</a>';
            }
            $names = $recipient['names'] !== [] ? implode('; ', $recipient['names']) : 'Unknown person';
            $body .= '<tr><td>' . $escape($names) . '<br><span class="muted">' . implode(' · ', $profileLinks) . '</span></td>'
                . '<td>' . $escape($recipient['contact']) . '</td><td>' . $escape(implode(', ', $recipient['sources']) ?: 'Not recorded') . '</td>'
                . '<td>' . $escape(implode(', ', $recipient['interests']) ?: 'Not recorded') . '</td></tr>';
        }
        $body .= '</tbody></table><p class="muted">The preview is limited to 200 recipients. Contact details are not copied into the approval audit log.</p>';
    }

    return $renderPage($response, 200, 'Prepare a communication campaign', $body);
});

$app->post('/iskcon-communications/campaigns/new', function (Request $request, Response $response) use (
    $plugin,
    $renderHandoff,
    $renderPage,
    $escape,
    $accessDeniedBody
): Response {
    if (!$plugin->canCurrentUserCoordinate()) {
        return $renderPage($response, 403, 'Campaign access denied', $accessDeniedBody);
    }
    try {
        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];
        if (!CSRFUtils::validateToken((string) ($body['csrf_token'] ?? ''), 'iskcon-campaign-draft')) {
            throw new RuntimeException('The campaign form expired. Rebuild the audience and try again.');
        }
        $title = trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) ($body['title'] ?? ''))));
        $message = trim(strip_tags((string) ($body['message'] ?? '')));
        if ($title === '' || mb_strlen($title) > 160 || $message === '' || mb_strlen($message) > 4000) {
            throw new InvalidArgumentException('Add a title and a plain-text message within the displayed limits.');
        }
        $audience = $plugin->buildAudience(
            strtolower((string) ($body['channel'] ?? '')),
            strtolower((string) ($body['interest'] ?? ''))
        );
        if ($audience['recipients'] === []) {
            throw new InvalidArgumentException('This audience no longer has any eligible recipients.');
        }
        return $renderHandoff(
            $response,
            'Saving campaign draft',
            'The consent snapshot and exact message are being moved to the private approval queue.',
            $plugin->getCampaignDraftEndpoint(),
            $plugin->createCampaignDraftAssertion($audience, $title, $message)
        );
    } catch (InvalidArgumentException|RuntimeException $error) {
        return $renderPage($response, 400, 'Campaign draft not created', '<h1>Campaign draft not created</h1><p class="error">' . $escape($error->getMessage()) . '</p><p><a class="button" href="/plugins/iskcon-communications/audiences">Return to campaign preparation</a></p>');
    } catch (Throwable $error) {
        LoggerUtils::getAppLogger()->error('Communication campaign draft failed', ['plugin' => $plugin->getId(), 'exception' => $error->getMessage()]);
        return $renderPage($response, 503, 'Campaign draft not created', '<h1>Campaign draft not created</h1><p class="error">No campaign was saved. Please try again later.</p>');
    }
});

$app->get('/iskcon-communications/audiences.csv', function (Request $request, Response $response) use ($renderPage): Response {
    return $renderPage(
        $response,
        403,
        'Campaign approval required',
        '<h1>Campaign approval required</h1><p>Direct audience exports are disabled. Create a campaign draft and obtain approval from a separately nominated approver.</p><p><a class="button" href="/plugins/iskcon-communications/audiences">Prepare a campaign</a></p>'
    );
});

$app->get('/iskcon-communications/delivery', function (Request $request, Response $response) use (
    $plugin,
    $escape,
    $renderPage,
    $accessDeniedBody
): Response {
    if (!$plugin->canCurrentUserAccessCampaigns()) {
        return $renderPage($response, 403, 'Delivery safety access denied', $accessDeniedBody);
    }
    try {
        $status = $plugin->deliveryStatus();
    } catch (Throwable $error) {
        LoggerUtils::getAppLogger()->error('Communication delivery status failed', [
            'plugin' => $plugin->getId(),
            'exception' => $error->getMessage(),
        ]);
        return $renderPage($response, 503, 'Delivery safety center unavailable', '<h1>Delivery safety center unavailable</h1><p class="error">No delivery or suppression data was changed.</p>');
    }

    $query = $request->getQueryParams();
    $notice = match ((string) ($query['result'] ?? '')) {
        'suppressed' => '<div class="notice"><strong>Suppression saved.</strong> Future audiences for that channel will exclude the contact.</div>',
        'already-suppressed' => '<div class="notice"><strong>Already suppressed.</strong> No duplicate record was added.</div>',
        'sandbox-checked' => '<div class="notice"><strong>Sandbox check passed.</strong> The fictional delivery lifecycle was recorded; no message was sent.</div>',
        'sandbox-duplicate' => '<div class="notice"><strong>Sandbox check already passed today.</strong> Idempotency prevented a duplicate.</div>',
        default => '',
    };
    $mode = (string) $status['mode'];
    $suppressions = $status['suppressions'];
    $sandbox = $status['sandbox'];
    $modeLabel = $mode === 'sandbox' ? 'Local sandbox' : 'Delivery disabled';
    $csrfSuppression = CSRFUtils::generateToken('iskcon-communication-suppression');
    $csrfSandbox = CSRFUtils::generateToken('iskcon-delivery-self-check');

    $body = '<p><a href="/plugins/iskcon-communications/campaigns/launch">← Campaigns</a> · <a href="/plugins/iskcon-communications/audiences">Prepare an audience</a></p>'
        . '<h1>Delivery safety center</h1><p class="lede">This phase enforces opt-outs and proves the provider handoff lifecycle without contacting anyone. Real email and WhatsApp delivery remains locked until the temple selects and configures approved providers.</p>'
        . $notice
        . '<div class="readiness">'
        . '<article><span class="status safe">Active</span><h2>Suppression registry</h2><p><strong>' . $escape($suppressions['total']) . '</strong> contact points are blocked from future audiences.</p><p class="muted">' . $escape($suppressions['email']) . ' email · ' . $escape($suppressions['whatsapp']) . ' WhatsApp</p></article>'
        . '<article><span class="status">' . $escape($modeLabel) . '</span><h2>Email delivery</h2><p>No real provider credentials are present. Approved CSV export remains the controlled fallback.</p></article>'
        . '<article><span class="status">' . $escape($modeLabel) . '</span><h2>WhatsApp delivery</h2><p>No WhatsApp Business sender or webhook is connected. The CRM cannot send a WhatsApp message.</p></article>'
        . '<article><span class="status safe">PII-free audit</span><h2>Sandbox checks</h2><p><strong>' . $escape($sandbox['checks']) . '</strong> accepted fictional checks recorded.</p><p class="muted">Recipient addresses and phone numbers are never written to this ledger.</p></article>'
        . '</div>';

    if ($plugin->canCurrentUserCoordinate()) {
        $body .= '<h2>Record an opt-out</h2><p class="lede">Use this when a devotee asks not to receive a channel. Only a keyed identifier is stored; the address or phone number is not copied into the suppression log.</p>'
            . '<form class="draft compact" method="post" action="/plugins/iskcon-communications/delivery/suppressions">'
            . '<input type="hidden" name="csrf_token" value="' . $escape($csrfSuppression) . '">'
            . '<label>Channel<select name="channel" required><option value="email">Email</option><option value="whatsapp">WhatsApp</option></select></label>'
            . '<label>Email address or WhatsApp phone<input name="contact" maxlength="254" autocomplete="off" required></label>'
            . '<label>Reason<input name="reason" maxlength="180" value="Contact requested opt-out" required></label>'
            . '<button type="submit">Record suppression</button></form>';
        if ($mode === 'sandbox') {
            $body .= '<h2>Safe delivery self-check</h2><p class="lede">These checks use reserved fictional identifiers and write only hashed audit references. They do not connect to the internet or send messages.</p><div class="actions">'
                . '<form method="post" action="/plugins/iskcon-communications/delivery/self-check"><input type="hidden" name="csrf_token" value="' . $escape($csrfSandbox) . '"><input type="hidden" name="channel" value="email"><button type="submit">Check email lifecycle</button></form>'
                . '<form method="post" action="/plugins/iskcon-communications/delivery/self-check"><input type="hidden" name="csrf_token" value="' . $escape($csrfSandbox) . '"><input type="hidden" name="channel" value="whatsapp"><button type="submit">Check WhatsApp lifecycle</button></form></div>';
        }
    }

    $body .= '<h2>Still required before real delivery</h2><ul class="checklist"><li>Select temple-controlled email and WhatsApp Business providers.</li><li>Complete data-processing, sender-verification, and privacy review.</li><li>Connect signed webhooks for delivery, failure, and unsubscribe events.</li><li>Run fictional end-to-end tests, then approve a limited production pilot.</li></ul>';
    return $renderPage($response, 200, 'Delivery safety center', $body);
});

$app->post('/iskcon-communications/delivery/suppressions', function (Request $request, Response $response) use (
    $plugin,
    $escape,
    $renderPage,
    $accessDeniedBody
): Response {
    if (!$plugin->canCurrentUserCoordinate()) {
        return $renderPage($response, 403, 'Suppression access denied', $accessDeniedBody);
    }
    try {
        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];
        if (!CSRFUtils::validateToken((string) ($body['csrf_token'] ?? ''), 'iskcon-communication-suppression')) {
            throw new RuntimeException('The suppression form expired. Reload the safety center and try again.');
        }
        $result = $plugin->suppressContact(
            strtolower(trim((string) ($body['channel'] ?? ''))),
            trim((string) ($body['contact'] ?? '')),
            trim((string) ($body['reason'] ?? ''))
        );
        $outcome = $result['created'] ? 'suppressed' : 'already-suppressed';
        return $response->withStatus(303)->withHeader('Location', '/plugins/iskcon-communications/delivery?result=' . $outcome);
    } catch (InvalidArgumentException|RuntimeException $error) {
        return $renderPage($response, 400, 'Suppression not saved', '<h1>Suppression not saved</h1><p class="error">' . $escape($error->getMessage()) . '</p><p>No contact data was changed.</p><p><a class="button" href="/plugins/iskcon-communications/delivery">Return to delivery safety</a></p>');
    } catch (Throwable $error) {
        LoggerUtils::getAppLogger()->error('Communication suppression failed', ['plugin' => $plugin->getId(), 'exception' => $error->getMessage()]);
        return $renderPage($response, 503, 'Suppression not saved', '<h1>Suppression not saved</h1><p class="error">No suppression was recorded. Please try again later.</p>');
    }
});

$app->post('/iskcon-communications/delivery/self-check', function (Request $request, Response $response) use (
    $plugin,
    $escape,
    $renderPage,
    $accessDeniedBody
): Response {
    if (!$plugin->canCurrentUserCoordinate()) {
        return $renderPage($response, 403, 'Delivery check access denied', $accessDeniedBody);
    }
    try {
        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];
        if (!CSRFUtils::validateToken((string) ($body['csrf_token'] ?? ''), 'iskcon-delivery-self-check')) {
            throw new RuntimeException('The self-check form expired. Reload the safety center and try again.');
        }
        $result = $plugin->runDeliverySelfCheck(strtolower(trim((string) ($body['channel'] ?? ''))));
        $outcome = $result['duplicate'] ? 'sandbox-duplicate' : 'sandbox-checked';
        return $response->withStatus(303)->withHeader('Location', '/plugins/iskcon-communications/delivery?result=' . $outcome);
    } catch (InvalidArgumentException|RuntimeException $error) {
        return $renderPage($response, 400, 'Delivery self-check failed', '<h1>Delivery self-check failed</h1><p class="error">' . $escape($error->getMessage()) . '</p><p>No real message was sent.</p><p><a class="button" href="/plugins/iskcon-communications/delivery">Return to delivery safety</a></p>');
    } catch (Throwable $error) {
        LoggerUtils::getAppLogger()->error('Communication delivery self-check failed', ['plugin' => $plugin->getId(), 'exception' => $error->getMessage()]);
        return $renderPage($response, 503, 'Delivery self-check failed', '<h1>Delivery self-check failed</h1><p class="error">No real message was sent. Please try again later.</p>');
    }
});

$app->post('/iskcon-communications/campaigns/export', function (Request $request, Response $response) use (
    $plugin,
    $safeCell,
    $renderPage,
    $accessDeniedBody
): Response {
    if (!$plugin->canCurrentUserCoordinate()) {
        return $renderPage($response, 403, 'Campaign export denied', $accessDeniedBody);
    }
    try {
        $body = $request->getParsedBody();
        $approval = $plugin->verifyApprovedExportAssertion(
            is_array($body) ? (string) ($body['assertion'] ?? '') : ''
        );
        $used = is_array($_SESSION['iskcon_campaign_export_nonces'] ?? null)
            ? $_SESSION['iskcon_campaign_export_nonces']
            : [];
        foreach ($used as $nonce => $expiry) {
            if (!is_int($expiry) || $expiry < time()) {
                unset($used[$nonce]);
            }
        }
        $approvalNonce = (string) $approval['jti'];
        if (isset($used[$approvalNonce])) {
            throw new RuntimeException('This approved export handoff was already used. Open the approved campaign again.');
        }
        $used[$approvalNonce] = (int) $approval['exp'];
        $_SESSION['iskcon_campaign_export_nonces'] = array_slice($used, -20, null, true);
        $audience = $plugin->buildAudience((string) $approval['channel'], (string) $approval['interest']);
        $currentCount = count($audience['recipients']);
        $currentFingerprint = CampaignApproval::audienceFingerprint($audience['recipients']);
        if (
            $currentCount !== (int) $approval['recipientCount']
            || !hash_equals((string) $approval['audienceFingerprint'], $currentFingerprint)
        ) {
            return $renderPage(
                $response,
                409,
                'Audience changed after approval',
                '<h1>Audience changed after approval</h1><p class="error">A contact, consent, suppression, family status, or interest changed. No contact data was exported.</p><p>Create a new campaign draft so an approver can review the current recipient count.</p><p><a class="button" href="/plugins/iskcon-communications/audiences">Prepare a new campaign</a></p>'
            );
        }

        $stream = fopen('php://temp', 'w+');
        if ($stream === false) {
            throw new RuntimeException('The approved CSV could not be prepared.');
        }
        fputcsv($stream, ['Names', $approval['channel'] === 'email' ? 'Email' : 'Mobile Phone', 'ChurchCRM Person IDs', 'Contact Sources', 'Recorded Interests', 'Consent'], ',', '"', '');
        foreach ($audience['recipients'] as $recipient) {
            fputcsv($stream, array_map($safeCell, [
                implode('; ', $recipient['names']),
                $recipient['contact'],
                implode('; ', $recipient['personIds']),
                implode('; ', $recipient['sources']),
                implode('; ', $recipient['interests']),
                'Confirmed',
            ]), ',', '"', '');
        }
        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);
        if ($csv === false) {
            throw new RuntimeException('The approved CSV could not be prepared.');
        }
        $plugin->recordApprovedExport($approval, $currentCount);
        $response->getBody()->write($csv);
        $filename = (string) $approval['channel'] . '-approved-campaign-' . gmdate('Y-m-d') . '.csv';
        return $response
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('Pragma', 'no-cache')
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('X-Content-Type-Options', 'nosniff');
    } catch (Throwable $error) {
        LoggerUtils::getAppLogger()->warning('Approved campaign export rejected', [
            'plugin' => $plugin->getId(),
            'exception' => $error->getMessage(),
        ]);
        return $renderPage(
            $response,
            400,
            'Approved campaign export rejected',
            '<h1>Approved campaign export rejected</h1><p class="error">The approval was invalid, expired, or already used. Open the approved campaign and try again.</p><p>No contact data was exported.</p>'
        );
    }
});
