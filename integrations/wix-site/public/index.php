<?php

declare(strict_types=1);

$requestPath = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
$staticFile = __DIR__ . $requestPath;
if (PHP_SAPI === 'cli-server' && $requestPath !== '/' && is_file($staticFile)) {
    return false;
}

/**
 * Only permit plain HTTP(S) URLs without credentials. These values become
 * browser destinations in the local design preview and production handoff.
 */
function sitePreviewUrl(string $environmentName, string $fallback): string
{
    $candidate = trim((string) (getenv($environmentName) ?: $fallback));
    $parts = parse_url($candidate);
    if (
        !is_array($parts)
        || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
        || !isset($parts['host'])
        || isset($parts['user'])
        || isset($parts['pass'])
    ) {
        return $fallback;
    }

    return $candidate;
}

function siteEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function siteOrigin(string $url): string
{
    $parts = parse_url($url);
    if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
        return '';
    }
    $origin = strtolower((string) $parts['scheme']) . '://' . strtolower((string) $parts['host']);
    if (isset($parts['port'])) {
        $origin .= ':' . (int) $parts['port'];
    }

    return $origin;
}

function siteNavLink(string $path, string $label, string $currentPath): string
{
    $current = $path === $currentPath ? ' aria-current="page"' : '';
    return '<a href="' . siteEscape($path) . '"' . $current . '>' . siteEscape($label) . '</a>';
}

$routes = [
    '/' => ['Home', 'A welcoming Hare Krishna temple community in Round Rock, Texas.'],
    '/visit' => ['Visit', 'Plan a welcoming visit to ISKCON of Round Rock.'],
    '/programs' => ['Programs', 'Current temple programs, gatherings, classes, and festivals.'],
    '/vidya' => ['Bhakti Vidya', 'Gopal Vidya, Govinda Vidya, and Gauranga Vidya learning paths.'],
    '/seva' => ['Seva', 'Offer your time and talents in service to the temple community.'],
    '/support' => ['Support', 'Support approved ISKCON of Round Rock temple campaigns.'],
    '/about' => ['About', 'The story, mission, and spiritual foundation of ISKCON of Round Rock.'],
    '/contact-us' => ['Contact', 'Contact ISKCON of Round Rock and choose how to stay connected.'],
    '/integration-preview' => ['Integration check', 'Development-only Wix integration acceptance page.'],
];

$isKnownRoute = isset($routes[$requestPath]);
if (!$isKnownRoute) {
    http_response_code(404);
}

$operationsUrl = sitePreviewUrl(
    'ISKCON_WIX_PREVIEW_OPERATIONS_URL',
    'http://iskcon-round-rock-crm.ddev.site:8085/'
);
$operationsOrigin = rtrim(siteOrigin($operationsUrl), '/');
$feedUrl = $operationsOrigin . '/api/v1/site-feed';
$intakeUrl = sitePreviewUrl(
    'ISKCON_WIX_PREVIEW_INTAKE_URL',
    'http://iskcon-round-rock-crm.ddev.site:8081/join?source=https%3A%2F%2Fwww.roundrockiskcon.com%2Fcontact-us'
);
$memberUrl = sitePreviewUrl(
    'ISKCON_WIX_PREVIEW_MEMBER_URL',
    'http://localhost:19007/account'
);

$pageTitle = $isKnownRoute ? $routes[$requestPath][0] : 'Page not found';
$pageDescription = $isKnownRoute ? $routes[$requestPath][1] : 'The requested page is not available.';
$showAll = $requestPath === '/';
$show = static fn (string $route): bool => $showAll || $requestPath === $route;
$sectionHeadingTag = $showAll ? 'h2' : 'h1';

$connectSources = array_filter(array_unique(["'self'", siteOrigin($feedUrl)]));
$frameSources = array_filter(array_unique([siteOrigin($operationsUrl), siteOrigin($intakeUrl)]));

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
header(
    "Content-Security-Policy: default-src 'none'; base-uri 'none'; "
    . "connect-src " . implode(' ', $connectSources) . "; "
    . "frame-src " . implode(' ', $frameSources) . "; "
    . "img-src 'self' data:; style-src 'self'; script-src 'self'; "
    . "font-src 'self'; form-action 'none'; frame-ancestors 'none'"
);
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="description" content="<?= siteEscape($pageDescription) ?>">
  <meta name="theme-color" content="#5b1827">
  <title><?= siteEscape($pageTitle) ?> | ISKCON of Round Rock</title>
  <link rel="icon" href="/assets/lotus-mark.svg" type="image/svg+xml">
  <link rel="stylesheet" href="/assets/wix-preview.css">
  <script src="/assets/wix-preview.js" defer></script>
</head>
<body data-feed-url="<?= siteEscape($feedUrl) ?>" data-operations-origin="<?= siteEscape($operationsOrigin) ?>">
  <a class="skip-link" href="#main-content">Skip to main content</a>
  <div class="preview-banner" role="status">
    <strong>Development preview</strong>
    <span>This is the proposed Wix Studio website and is not live.</span>
    <a href="/integration-preview">Test CRM connections</a>
  </div>

  <header class="site-header">
    <a class="brand" href="/" aria-label="ISKCON of Round Rock home">
      <img src="/assets/lotus-mark.svg" width="52" height="52" alt="">
      <span>ISKCON of Round Rock<small>Hare Krishna Temple</small></span>
    </a>
    <button class="menu-toggle" type="button" aria-expanded="false" aria-controls="site-navigation">
      <span class="sr-only">Open navigation</span>
      <span aria-hidden="true"></span><span aria-hidden="true"></span><span aria-hidden="true"></span>
    </button>
    <nav id="site-navigation" aria-label="Main navigation">
      <?= siteNavLink('/visit', 'Visit', $requestPath) ?>
      <?= siteNavLink('/programs', 'Programs', $requestPath) ?>
      <?= siteNavLink('/vidya', 'Vidya', $requestPath) ?>
      <?= siteNavLink('/seva', 'Seva', $requestPath) ?>
      <?= siteNavLink('/support', 'Support', $requestPath) ?>
      <?= siteNavLink('/about', 'About', $requestPath) ?>
      <a class="nav-member" href="<?= siteEscape($memberUrl) ?>">Member login</a>
    </nav>
  </header>

  <main id="main-content">
    <?php if (!$isKnownRoute): ?>
      <section class="page-intro narrow-page section-shell">
        <div><p class="eyebrow">404</p><h1>We could not find that page.</h1><p>The website draft may have moved while it is being prepared.</p><a class="button" href="/">Return home</a></div>
      </section>
    <?php endif; ?>

    <?php if ($showAll): ?>
      <section class="hero section-shell">
        <div class="hero-copy">
          <p class="eyebrow light">Hare Krishna · Everyone is welcome</p>
          <h1>A place to gather, learn, serve, and grow.</h1>
          <p>Join a welcoming spiritual community centered on bhakti-yoga, kirtan, sacred wisdom, festivals, and prasadam in the heart of Round Rock.</p>
          <div class="hero-actions"><a class="button gold" href="/visit">Plan your visit</a><a class="button ghost" href="/programs">Explore programs</a></div>
          <p class="mantra">Hare Krishna Hare Krishna · Krishna Krishna Hare Hare<br>Hare Rama Hare Rama · Rama Rama Hare Hare</p>
        </div>
        <aside class="welcome-card" aria-label="Next steps">
          <img src="/assets/lotus-mark.svg" width="64" height="64" alt="">
          <p class="card-kicker">Weekly gathering</p><h2>Sunday Feast</h2>
          <p>Kirtan, Bhagavad-gita discussion, arati, community, and prasadam.</p>
          <div class="notice-chip">Final schedule awaiting leadership confirmation</div>
          <a href="/visit">What to expect <span aria-hidden="true">→</span></a>
        </aside>
      </section>

      <section class="quick-links section-shell" aria-label="Popular destinations">
        <a href="/visit"><span>01</span><strong>Visit the temple</strong><small>Location and first-visit guidance</small></a>
        <a href="/vidya"><span>02</span><strong>Bhakti Vidya</strong><small>Three learning paths for young devotees</small></a>
        <a href="/seva"><span>03</span><strong>Offer seva</strong><small>Serve with your time and talents</small></a>
        <a href="/support"><span>04</span><strong>Support the mission</strong><small>Approved campaigns and contributions</small></a>
      </section>
    <?php endif; ?>

    <?php if ($show('/visit')): ?>
      <section class="page-intro section-shell <?= $showAll ? 'home-section' : '' ?>">
        <div><p class="eyebrow">Your first visit</p><<?= $sectionHeadingTag ?>><?= $showAll ? 'Come as you are.' : 'Plan your visit.' ?></<?= $sectionHeadingTag ?>><p>You do not need prior experience to visit. Our community welcomes families, students, neighbors, and anyone sincerely curious about Krishna consciousness.</p></div>
        <div class="address-card"><span class="symbol" aria-hidden="true">⌖</span><div><strong>4305 Sam Bass Road</strong><br>Round Rock, Texas 78681</div><a href="https://www.google.com/maps/search/?api=1&amp;query=4305%20Sam%20Bass%20Road%20Round%20Rock%20TX%2078681">Open directions</a></div>
      </section>
      <section class="visit-grid section-shell">
        <article><span aria-hidden="true">01</span><h2>Arrive comfortably</h2><p>Modest, comfortable clothing is welcome. Shoes are removed before entering the temple room; a designated area will be available.</p></article>
        <article><span aria-hidden="true">02</span><h2>Join at your pace</h2><p>You may sit, listen, chant, or observe. Please ask a host if you would like help understanding any part of the program.</p></article>
        <article><span aria-hidden="true">03</span><h2>Share prasadam</h2><p>Sunday gatherings generally conclude with sanctified vegetarian food. Allergy and accessibility wording will be confirmed before launch.</p></article>
      </section>
      <section class="approval-note section-shell" role="note"><strong>Content approval needed:</strong> final darshan hours, Sunday schedule, parking instructions, accessibility details, and a staffed phone number will be added only after temple leadership confirms them.</section>
    <?php endif; ?>

    <?php if ($show('/programs')): ?>
      <section class="section-heading section-shell <?= $showAll ? 'home-section' : 'page-heading' ?>">
        <div><p class="eyebrow">Gather with us</p><<?= $sectionHeadingTag ?>><?= $showAll ? 'Life at the temple.' : 'Programs and festivals.' ?></<?= $sectionHeadingTag ?>></div>
        <p>Recurring gatherings and special festivals will be published once by nominated coordinators and displayed here from Temple Operations.</p>
      </section>
      <section class="program-foundation section-shell" aria-label="Core programs">
        <article class="feature-card sunday"><span class="card-kicker">Weekly</span><h2>Sunday Feast</h2><p>Kirtan, sacred discussion, arati, fellowship, and prasadam for the whole community.</p></article>
        <article class="feature-card"><span class="card-kicker">Learning</span><h2>Discover Yourself</h2><p>Explore practical wisdom from the Bhagavad-gita and the principles of bhakti-yoga.</p></article>
        <article class="feature-card"><span class="card-kicker">Culture</span><h2>Bharatanatyam</h2><p>Classical dance learning that connects devotion, expression, discipline, and community.</p></article>
        <article class="feature-card"><span class="card-kicker">Celebration</span><h2>Festivals</h2><p>Celebrate Janmashtami, Gaura Purnima, Ratha Yatra, and other sacred occasions together.</p></article>
      </section>
      <section class="live-section section-shell" data-feed-section="offerings">
        <div class="live-heading"><div><p class="eyebrow">Approved live feed</p><h2>Current happenings</h2></div><span class="feed-status" data-feed-status>Connecting to Temple Operations…</span></div>
        <div class="dynamic-grid" data-feed-list="offerings" aria-live="polite"><div class="skeleton"></div><div class="skeleton"></div><div class="skeleton"></div></div>
      </section>
    <?php endif; ?>

    <?php if ($show('/vidya')): ?>
      <section class="vidya-intro <?= $showAll ? 'home-section' : '' ?>">
        <div class="section-shell"><p class="eyebrow light">Bhakti Vidya</p><<?= $sectionHeadingTag ?>>Wisdom for every stage of growing up.</<?= $sectionHeadingTag ?>><p>Stories, verses, friendship, reflection, and service help young devotees connect spiritual learning with everyday life.</p></div>
      </section>
      <section class="vidya-tracks section-shell">
        <article><span class="track-number">01</span><p class="card-kicker">Foundations</p><h2>Gopal Vidya</h2><p>Stories from the Ramayana and Mahabharata, simple Bhagavad-gita verses, music, crafts, and joyful devotional habits.</p><ul><li>Class announcements</li><li>Family resources</li><li>Practice reminders</li></ul></article>
        <article><span class="track-number">02</span><p class="card-kicker">Understanding</p><h2>Govinda Vidya</h2><p>Verse recitation with meaning, character development, collaborative activities, and questions grounded in Vedic wisdom.</p><ul><li>Assignments and resources</li><li>Schedule updates</li><li>Registration status</li></ul></article>
        <article><span class="track-number">03</span><p class="card-kicker">Application</p><h2>Gauranga Vidya</h2><p>Youth sanga focused on applying Bhagavad-gita principles to relationships, choices, service, study, and modern life.</p><ul><li>Youth announcements</li><li>Discussion resources</li><li>Class changes</li></ul></article>
      </section>
      <section class="member-callout section-shell"><div><p class="eyebrow light">For registered families</p><h2>Class updates follow you.</h2><p>Members see only updates for the classes connected to their family, including announcements, resources, assignments, schedule changes, and cancellations.</p></div><a class="button gold" href="<?= siteEscape($memberUrl) ?>">Open My Temple</a></section>
      <section class="approval-note section-shell" role="note"><strong>Content approval needed:</strong> exact age or grade ranges, term dates, teachers, classroom safety wording, pickup rules, and final weekly times must be approved before registration opens.</section>
    <?php endif; ?>

    <?php if ($show('/seva')): ?>
      <section class="section-heading section-shell <?= $showAll ? 'home-section' : 'page-heading' ?>">
        <div><p class="eyebrow">Offer your talents</p><<?= $sectionHeadingTag ?>><?= $showAll ? 'Seva brings us together.' : 'Find your seva.' ?></<?= $sectionHeadingTag ?>></div>
        <p>Help welcome guests, prepare prasadam, support festivals, care for the temple, teach, communicate, or lend a professional skill.</p>
      </section>
      <section class="seva-values section-shell">
        <article><span aria-hidden="true">✦</span><h2>Serve together</h2><p>Clear shifts, coordinators, and capacity make volunteering easier for families and teams.</p></article>
        <article><span aria-hidden="true">✦</span><h2>Know what to expect</h2><p>Each opportunity can include timing, location, skills, instructions, and status.</p></article>
        <article><span aria-hidden="true">✦</span><h2>See your activity</h2><p>Signed-in members can review commitments, approvals, and completed seva hours privately.</p></article>
      </section>
      <section class="live-section section-shell" data-feed-section="sevaOpportunities">
        <div class="live-heading"><div><p class="eyebrow">Approved live feed</p><h2>Open seva opportunities</h2></div><span class="feed-status" data-feed-status>Connecting to Temple Operations…</span></div>
        <div class="dynamic-grid" data-feed-list="sevaOpportunities" aria-live="polite"><div class="skeleton"></div><div class="skeleton"></div><div class="skeleton"></div></div>
      </section>
    <?php endif; ?>

    <?php if ($show('/support')): ?>
      <section class="support-hero <?= $showAll ? 'home-section' : '' ?>"><div class="section-shell"><p class="eyebrow light">Support the temple</p><<?= $sectionHeadingTag ?>>Help nourish a home for bhakti.</<?= $sectionHeadingTag ?>><p>Support programs, prasadam distribution, education, festivals, service, and the future of the Round Rock temple community.</p></div></section>
      <section class="live-section section-shell" data-feed-section="campaigns">
        <div class="live-heading"><div><p class="eyebrow">Leadership-approved</p><h2>Current campaigns</h2></div><span class="feed-status" data-feed-status>Connecting to Temple Operations…</span></div>
        <div class="dynamic-grid" data-feed-list="campaigns" aria-live="polite"><div class="skeleton"></div><div class="skeleton"></div></div>
      </section>
      <section class="giving-boundary section-shell"><div><span class="symbol" aria-hidden="true">✓</span><h2>Contribution safeguards</h2></div><ul><li>Only approved campaigns appear publicly.</li><li>Payment details remain with the selected payment provider.</li><li>Receipts and accounting stay in the private CRM.</li><li>Public recognition requires explicit donor consent.</li></ul></section>
      <section class="approval-note section-shell" role="note"><strong>Approval needed before accepting funds:</strong> payment provider, tax language, eligible legal entity, receipt wording, refund handling, donor-wall threshold, public-recognition consent, and campaign ownership.</section>
    <?php endif; ?>

    <?php if ($show('/about')): ?>
      <section class="about-hero section-shell <?= $showAll ? 'home-section' : '' ?>">
        <div><p class="eyebrow">Our community</p><<?= $sectionHeadingTag ?>>A spiritual home in Round Rock.</<?= $sectionHeadingTag ?>><p>ISKCON of Round Rock grew from years of spiritual and educational programs in the greater Austin area. Today, the temple brings neighbors together to study Vedic wisdom, worship, celebrate festivals, serve, and build lasting relationships.</p></div>
        <blockquote><span aria-hidden="true">“</span><p>Share the timeless practice of bhakti through welcoming community, sacred learning, joyful worship, and compassionate service.</p><cite>Proposed mission summary · leadership review required</cite></blockquote>
      </section>
      <section class="founder section-shell"><div class="founder-mark" aria-hidden="true"><img src="/assets/lotus-mark.svg" width="92" height="92" alt=""></div><div><p class="eyebrow">Founder-Ācārya</p><h2>His Divine Grace A.C. Bhaktivedanta Swami Prabhupāda</h2><p>Śrīla Prabhupāda founded the International Society for Krishna Consciousness and shared the teachings of bhakti-yoga around the world through communities, books, temples, and practical spiritual practice.</p><a href="https://vedabase.io/en/library/">Explore his books on Vedabase <span aria-hidden="true">↗</span></a></div></section>
    <?php endif; ?>

    <?php if ($show('/contact-us')): ?>
      <section class="contact-hero <?= $showAll ? 'home-section' : '' ?>"><div class="section-shell"><div><p class="eyebrow light">Questions and connection</p><<?= $sectionHeadingTag ?>>We would love to hear from you.</<?= $sectionHeadingTag ?>><p>Ask a question, learn about a program, offer seva, or choose the updates you would like to receive.</p></div><a class="button gold" href="<?= siteEscape($intakeUrl) ?>">Stay connected</a></div></section>
      <section class="contact-grid section-shell">
        <article><span class="card-kicker">Visit</span><h2>Temple address</h2><p>4305 Sam Bass Road<br>Round Rock, Texas 78681</p><a href="https://www.google.com/maps/search/?api=1&amp;query=4305%20Sam%20Bass%20Road%20Round%20Rock%20TX%2078681">Get directions <span aria-hidden="true">↗</span></a></article>
        <article><span class="card-kicker">Email</span><h2>General questions</h2><p>iskconofroundrock@gmail.com</p><a href="mailto:iskconofroundrock@gmail.com">Send an email</a></article>
        <article><span class="card-kicker">Preferences</span><h2>You stay in control</h2><p>Email and WhatsApp permission are selected separately. A nominated reviewer checks every new contact request.</p><a href="<?= siteEscape($intakeUrl) ?>">Choose updates</a></article>
      </section>
    <?php endif; ?>

    <?php if ($requestPath === '/integration-preview'): ?>
      <section class="section-heading section-shell page-heading"><div><p class="eyebrow">Development-only</p><h1>CRM integration check.</h1></div><p>This page validates the secure public components before they are placed in a private Wix Studio draft. No staff or member pages are framed.</p></section>
      <section class="integration-boundary section-shell" aria-label="Public and private boundary"><article><strong>Public Wix site</strong><span>Approved content and links</span></article><article><strong>Temple Operations</strong><span>Forms, publishing, and review</span></article><article><strong>Private CRM</strong><span>People, families, finance, and permissions</span></article></section>
      <section class="embed-section section-shell"><div class="section-heading"><div><p class="eyebrow">Public component</p><h2>Programs, seva, support, and contact</h2></div></div><iframe class="operations-frame" src="<?= siteEscape($operationsUrl) ?>" title="ISKCON of Round Rock public Temple Operations" loading="eager" sandbox="allow-forms allow-same-origin"></iframe></section>
      <section class="embed-section section-shell"><div class="section-heading"><div><p class="eyebrow">Safe contact intake</p><h2>Stay connected</h2></div></div><iframe class="intake-frame" src="<?= siteEscape($intakeUrl) ?>" title="ISKCON of Round Rock stay connected form" loading="lazy" sandbox="allow-forms allow-same-origin"></iframe></section>
    <?php endif; ?>
  </main>

  <footer>
    <div class="footer-main section-shell">
      <div class="footer-brand"><img src="/assets/lotus-mark.svg" width="58" height="58" alt=""><div><strong>ISKCON of Round Rock</strong><span>Hare Krishna Temple</span></div></div>
      <div><strong>Explore</strong><a href="/visit">Visit</a><a href="/programs">Programs</a><a href="/vidya">Bhakti Vidya</a><a href="/seva">Seva</a></div>
      <div><strong>Connect</strong><a href="/contact-us">Contact</a><a href="/support">Support</a><a href="<?= siteEscape($memberUrl) ?>">Member login</a></div>
      <div><strong>Temple</strong><span>4305 Sam Bass Road<br>Round Rock, TX 78681</span><a href="mailto:iskconofroundrock@gmail.com">iskconofroundrock@gmail.com</a></div>
    </div>
    <div class="footer-bottom section-shell"><span>Development draft · not the live website</span><span>Private staff CRM is intentionally not linked publicly.</span></div>
  </footer>
</body>
</html>
