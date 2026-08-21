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

echo "ISKCON website integration tests passed.\n";
