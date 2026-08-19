<?php

declare(strict_types=1);

use ChurchCRM\Plugins\IskconCommunications\AudienceBuilder;
use ChurchCRM\Plugins\IskconCommunications\AudienceConfigurationException;
use ChurchCRM\Plugins\IskconCommunications\IskconCommunicationsPlugin;
use ChurchCRM\Utils\LoggerUtils;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

$plugin = IskconCommunicationsPlugin::getInstance();
if ($plugin === null) {
    return;
}

$escape = static fn (mixed $value): string => htmlspecialchars(
    (string) $value,
    ENT_QUOTES | ENT_SUBSTITUTE,
    'UTF-8'
);
$renderPage = static function (Response $response, int $status, string $title, string $body): Response {
    $nonce = base64_encode(random_bytes(18));
    $escapedTitle = htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $escapedNonce = htmlspecialchars($nonce, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $style = 'html{color-scheme:light}body{margin:0;background:#f5f1e8;color:#2b241d;font-family:system-ui,-apple-system,sans-serif}'
        . 'header{background:#722f37;color:#fff;padding:1rem 5vw}header a{color:#fff;text-decoration:none}'
        . 'main{max-width:1180px;margin:auto;padding:2rem 5vw 4rem}h1{margin:.25rem 0}h2{margin-top:2rem}'
        . '.lede{max-width:780px;color:#574b3e}.notice,.error{padding:1rem;border-radius:.55rem;margin:1rem 0}'
        . '.notice{background:#fff7da;border:1px solid #d2a833}.error{background:#ffe8e6;border:1px solid #b7473e}'
        . '.filters{display:flex;flex-wrap:wrap;gap:1rem;align-items:end;background:#fff;padding:1rem;border-radius:.7rem;box-shadow:0 2px 9px #2b241d18}'
        . 'label{display:grid;gap:.35rem;font-weight:650}select,button,.button{font:inherit;border-radius:.4rem;padding:.65rem .8rem}'
        . 'select{min-width:220px;border:1px solid #8b8176;background:#fff}button,.button{border:0;background:#722f37;color:#fff;text-decoration:none;cursor:pointer}'
        . '.button.secondary{background:#5b5147}.cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(155px,1fr));gap:.8rem;margin:1.25rem 0}'
        . '.card{background:#fff;padding:1rem;border-radius:.6rem;border-left:4px solid #d2a833}.card strong{display:block;font-size:1.55rem}'
        . '.card span{font-size:.85rem;color:#665b50}table{width:100%;border-collapse:collapse;background:#fff;border-radius:.6rem;overflow:hidden}'
        . 'th,td{text-align:left;vertical-align:top;padding:.7rem;border-bottom:1px solid #e7e0d7}th{background:#eee5d6}'
        . 'td a{color:#722f37}.muted{color:#6d6256;font-size:.9rem}.actions{display:flex;gap:.7rem;flex-wrap:wrap;margin:1rem 0}'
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
$safeCell = static function (mixed $value): string {
    $cell = trim(is_scalar($value) ? (string) $value : '');
    if (preg_match('/^\s*[=+\-@]/u', $cell) === 1) {
        return "'" . $cell;
    }
    return $cell;
};
$querySelection = static function (Request $request): array {
    $query = $request->getQueryParams();
    return [
        is_string($query['channel'] ?? null) ? strtolower($query['channel']) : 'email',
        is_string($query['interest'] ?? null) ? strtolower($query['interest']) : 'all',
    ];
};
$accessDeniedBody = '<h1>Access denied</h1><p>Your ChurchCRM account has not been nominated to manage communication audiences.</p>';

$app->get('/iskcon-communications/audiences', function (Request $request, Response $response) use (
    $plugin,
    $escape,
    $renderPage,
    $querySelection,
    $accessDeniedBody
): Response {
    if (!$plugin->canCurrentUserManage()) {
        return $renderPage($response, 403, 'Communication audience access denied', $accessDeniedBody);
    }

    [$channel, $interest] = $querySelection($request);
    try {
        $audience = $plugin->buildAudience($channel, $interest);
    } catch (InvalidArgumentException $error) {
        return $renderPage(
            $response,
            400,
            'Invalid audience selection',
            '<h1>Invalid audience selection</h1><p class="error">' . $escape($error->getMessage()) . '</p>'
                . '<p><a class="button" href="/plugins/iskcon-communications/audiences">Return to audiences</a></p>'
        );
    } catch (AudienceConfigurationException $error) {
        return $renderPage(
            $response,
            503,
            'Communication audience unavailable',
            '<h1>Communication audience unavailable</h1><p class="error">'
                . $escape($error->getMessage()) . '</p><p>No contact data was exported.</p>'
        );
    } catch (Throwable $error) {
        LoggerUtils::getAppLogger()->error('Communication audience could not be built', [
            'plugin' => $plugin->getId(),
            'exception' => $error->getMessage(),
        ]);
        return $renderPage(
            $response,
            503,
            'Communication audience unavailable',
            '<h1>Communication audience unavailable</h1><p class="error">ChurchCRM could not prepare this audience.</p>'
                . '<p>No contact data was exported.</p>'
        );
    }

    $summary = $audience['summary'];
    $channelLabel = $channel === 'email' ? 'Email' : 'WhatsApp';
    $body = '<p><a href="/v2/dashboard">← ChurchCRM dashboard</a></p><h1>Communication audiences</h1>'
        . '<p class="lede">Prepare a consent-checked list for a coordinator-managed message. This screen does not send anything or connect to an outside provider.</p>'
        . '<div class="notice"><strong>Privacy checkpoint:</strong> Export only when a specific temple communication is ready. Keep the CSV private, do not upload it to an unapproved service, and delete working copies when finished.</div>'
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
        $body .= '<option value="' . $escape($interestValue) . '"' . $selected . '>'
            . $escape($interestLabel) . '</option>';
    }
    $body .= '</select></label><button type="submit">Build audience</button></form>'
        . '<div class="cards">'
        . '<div class="card"><strong>' . $escape($summary['eligibleRecipients']) . '</strong><span>eligible ' . strtolower($channelLabel) . ' recipients</span></div>'
        . '<div class="card"><strong>' . $escape($summary['representedPeople']) . '</strong><span>represented people</span></div>'
        . '<div class="card"><strong>' . $escape($summary['consentBlockedRecipients']) . '</strong><span>contact points blocked by consent</span></div>'
        . '<div class="card"><strong>' . $escape($summary['missingContactPeople']) . '</strong><span>people missing a valid contact</span></div>';
    if ($channel === 'email') {
        $body .= '<div class="card"><strong>' . $escape($summary['doNotEmailRecipients']) . '</strong><span>Do Not Email contact points</span></div>';
    }
    if ($interest !== 'all') {
        $body .= '<div class="card"><strong>' . $escape($summary['interestFilteredRecipients']) . '</strong><span>contact points outside this interest</span></div>';
    }
    $body .= '<div class="card"><strong>' . $escape($summary['inactiveFamilyPeople']) . '</strong><span>inactive-family people excluded</span></div>'
        . '<div class="card"><strong>' . $escape($summary['duplicatesMerged']) . '</strong><span>duplicate people merged</span></div></div>';

    $exportUrl = '/plugins/iskcon-communications/audiences.csv?channel=' . rawurlencode($channel)
        . '&amp;interest=' . rawurlencode($interest);
    $body .= '<div class="actions"><a class="button" href="' . $exportUrl . '">Export private CSV</a>'
        . '<a class="button secondary" href="/v2/dashboard">Return to ChurchCRM</a></div>'
        . '<p class="muted">A recipient is a unique email address or mobile phone. Shared contact details are merged only after every active linked person has confirmed consent.</p>';

    if ($audience['recipients'] === []) {
        $body .= '<h2>No eligible recipients</h2><p>Review missing contact details and consent records in ChurchCRM; do not infer consent from an existing list.</p>';
    } else {
        $body .= '<h2>Preview</h2><table><thead><tr><th>People</th><th>' . $escape($channelLabel)
            . '</th><th>Source</th><th>Recorded interests</th></tr></thead><tbody>';
        foreach (array_slice($audience['recipients'], 0, 200) as $recipient) {
            $profileLinks = [];
            foreach ($recipient['personIds'] as $personId) {
                $profileLinks[] = '<a href="/v2/user/' . $escape($personId) . '">Person #' . $escape($personId) . '</a>';
            }
            $names = $recipient['names'] !== [] ? implode('; ', $recipient['names']) : 'Unknown person';
            $body .= '<tr><td>' . $escape($names) . '<br><span class="muted">'
                . implode(' · ', $profileLinks) . '</span></td>'
                . '<td>' . $escape($recipient['contact']) . '</td>'
                . '<td>' . $escape(implode(', ', $recipient['sources']) ?: 'Not recorded') . '</td>'
                . '<td>' . $escape(implode(', ', $recipient['interests']) ?: 'Not recorded') . '</td></tr>';
        }
        $body .= '</tbody></table>';
        if (count($audience['recipients']) > 200) {
            $body .= '<p class="muted">The preview shows the first 200 recipients. The private CSV contains all eligible recipients.</p>';
        }
    }

    return $renderPage($response, 200, 'Communication audiences', $body);
});

$app->get('/iskcon-communications/audiences.csv', function (Request $request, Response $response) use (
    $plugin,
    $safeCell,
    $querySelection
): Response {
    if (!$plugin->canCurrentUserManage()) {
        $response->getBody()->write('Access denied.');
        return $response
            ->withStatus(403)
            ->withHeader('Content-Type', 'text/plain; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store');
    }

    [$channel, $interest] = $querySelection($request);
    try {
        $audience = $plugin->buildAudience($channel, $interest);
        $stream = fopen('php://temp', 'w+');
        if ($stream === false) {
            throw new RuntimeException('The private CSV could not be prepared.');
        }
        fputcsv($stream, [
            'Names',
            $channel === 'email' ? 'Email' : 'Mobile Phone',
            'ChurchCRM Person IDs',
            'Contact Sources',
            'Recorded Interests',
            'Consent',
        ], ',', '"', '');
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
            throw new RuntimeException('The private CSV could not be prepared.');
        }
        $plugin->recordExport($channel, $interest, count($audience['recipients']));
        $response->getBody()->write($csv);
        $filename = $channel . '-audience-' . $interest . '-' . gmdate('Y-m-d') . '.csv';
        return $response
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('Pragma', 'no-cache')
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('X-Content-Type-Options', 'nosniff');
    } catch (InvalidArgumentException $error) {
        $response->getBody()->write($error->getMessage());
        return $response
            ->withStatus(400)
            ->withHeader('Content-Type', 'text/plain; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store');
    } catch (Throwable $error) {
        LoggerUtils::getAppLogger()->error('Communication audience CSV could not be built', [
            'plugin' => $plugin->getId(),
            'exception' => $error->getMessage(),
        ]);
        $response->getBody()->write('The communication audience is unavailable. No contact data was exported.');
        return $response
            ->withStatus(503)
            ->withHeader('Content-Type', 'text/plain; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store');
    }
});
