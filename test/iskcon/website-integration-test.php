#!/usr/bin/env php
<?php

declare(strict_types=1);

use function Iskcon\TempleOperations\renderPublicHome;
use function Iskcon\WebsiteIntegration\approvedWebsiteSourcePage;
use function Iskcon\WebsiteIntegration\currentWebsiteOrigin;
use function Iskcon\WebsiteIntegration\isWebsiteEmbedRequest;
use function Iskcon\WebsiteIntegration\normalizeWebsiteOrigins;
use function Iskcon\WebsiteIntegration\websiteFrameAncestorsPolicy;
use function Iskcon\WebsiteIntegration\withCurrentWebsiteOrigin;

require dirname(__DIR__, 2) . '/integrations/shared/WebsiteIntegration.php';
require dirname(__DIR__, 2) . '/integrations/temple-operations/src/TempleOperations.php';
require dirname(__DIR__, 2) . '/integrations/temple-operations/src/Templates.php';

function websiteIntegrationAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$origins = normalizeWebsiteOrigins(
    'https://WWW.roundrockiskcon.com/, https://roundrockiskcon.com, javascript:alert(1), https://evil.test/path',
    true
);
websiteIntegrationAssert(
    $origins === ['https://www.roundrockiskcon.com', 'https://roundrockiskcon.com'],
    'Website origin normalization accepted an unsafe or non-origin value.'
);
websiteIntegrationAssert(
    normalizeWebsiteOrigins('http://www.roundrockiskcon.com', true) === [],
    'Production website origins accepted HTTP.'
);

$server = [
    'HTTP_HOST' => 'join.roundrockiskcon.com',
    'HTTP_X_FORWARDED_PROTO' => 'https',
];
websiteIntegrationAssert(
    currentWebsiteOrigin($server) === 'https://join.roundrockiskcon.com',
    'The public service origin was not derived safely.'
);
websiteIntegrationAssert(
    in_array('https://join.roundrockiskcon.com', withCurrentWebsiteOrigin($origins, $server), true),
    'The public form service did not allow its own production origin.'
);

$source = approvedWebsiteSourcePage(
    'https://www.roundrockiskcon.com/contact-us?campaign=welcome#ignored',
    $origins,
    'https://www.roundrockiskcon.com/'
);
websiteIntegrationAssert(
    $source === 'https://www.roundrockiskcon.com/contact-us?campaign=welcome',
    'Approved source-page tracking did not preserve the safe path and query.'
);
websiteIntegrationAssert(
    approvedWebsiteSourcePage('https://attacker.example/contact', $origins, 'https://www.roundrockiskcon.com/')
        === 'https://www.roundrockiskcon.com/',
    'An unapproved source-page origin was retained.'
);

$framePolicy = websiteFrameAncestorsPolicy($origins);
websiteIntegrationAssert(
    $framePolicy === "'self' https://www.roundrockiskcon.com https://roundrockiskcon.com",
    'The frame-ancestor policy did not use only normalized origins.'
);
websiteIntegrationAssert(isWebsiteEmbedRequest(['embed' => 'wix']), 'The explicit Wix embed mode was not recognized.');
websiteIntegrationAssert(!isWebsiteEmbedRequest(['embed' => 'anything-else']), 'An unknown embed mode was accepted.');

$embeddedHtml = renderPublicHome([], str_repeat('a', 64), null, true);
websiteIntegrationAssert(str_contains($embeddedHtml, '<body class="is-embedded">'), 'Embedded public styling was not enabled.');
websiteIntegrationAssert(str_contains($embeddedHtml, 'action="/submit?embed=wix"'), 'Embedded form navigation did not preserve embed mode.');
websiteIntegrationAssert(!str_contains($embeddedHtml, 'ChurchCRM login'), 'Private CRM access appeared in the public website component.');

$preview = (string) file_get_contents(dirname(__DIR__, 2) . '/integrations/wix-site/public/index.php');
websiteIntegrationAssert(str_contains($preview, 'sandbox="allow-forms allow-same-origin"'), 'Preview frames are missing their sandbox.');
websiteIntegrationAssert(!str_contains($preview, 'crm.roundrockiskcon.com'), 'The Wix preview exposes a production CRM address.');
websiteIntegrationAssert(str_contains($preview, 'return false;'), 'The local preview does not pass static assets to the web server.');
websiteIntegrationAssert(
    is_file(dirname(__DIR__, 2) . '/integrations/wix-site/public/assets/wix-preview.css'),
    'The local Wix preview stylesheet is missing.'
);
websiteIntegrationAssert(
    is_file(dirname(__DIR__, 2) . '/integrations/wix-site/public/assets/wix-preview.js'),
    'The local Wix preview behavior is missing.'
);
websiteIntegrationAssert(
    is_file(dirname(__DIR__, 2) . '/integrations/wix-site/public/assets/lotus-mark.svg'),
    'The temporary public-site emblem is missing.'
);
foreach (['/visit', '/programs', '/vidya', '/seva', '/support', '/about', '/contact-us'] as $route) {
    websiteIntegrationAssert(str_contains($preview, "'{$route}' =>"), "The renovated site is missing {$route}.");
}
foreach (['Gopal Vidya', 'Govinda Vidya', 'Gauranga Vidya', 'Member login', 'data-feed-url'] as $requiredCopy) {
    websiteIntegrationAssert(str_contains($preview, $requiredCopy), "The renovated site is missing {$requiredCopy}.");
}
foreach (['iskconofroundrock@gmai.com', '11:00 PM', '2023', '2024', 'Zelle:', 'Venmo:'] as $staleOrUnapprovedCopy) {
    websiteIntegrationAssert(
        !str_contains($preview, $staleOrUnapprovedCopy),
        "The renovated preview retained stale or unapproved public copy: {$staleOrUnapprovedCopy}."
    );
}

$previewScript = (string) file_get_contents(dirname(__DIR__, 2) . '/integrations/wix-site/public/assets/wix-preview.js');
websiteIntegrationAssert(str_contains($previewScript, "credentials: 'omit'"), 'The public feed may send ambient credentials.');
websiteIntegrationAssert(str_contains($previewScript, 'textContent ='), 'Dynamic website content is not rendered as text.');
websiteIntegrationAssert(!str_contains($previewScript, 'innerHTML'), 'Dynamic website content uses unsafe HTML insertion.');

$redirects = (string) file_get_contents(dirname(__DIR__, 2) . '/integrations/wix-site/LEGACY_REDIRECTS.csv');
websiteIntegrationAssert(str_contains($redirects, '/events,/programs'), 'The stale event URL has no planned redirect.');
websiteIntegrationAssert(str_contains($redirects, '/temple-renovation,/support'), 'The legacy support URL has no planned redirect.');

echo "ISKCON website integration tests passed.\n";
