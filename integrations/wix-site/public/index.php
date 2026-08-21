<?php

declare(strict_types=1);

$previewPath = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
$previewStaticFile = __DIR__ . $previewPath;
if (PHP_SAPI === 'cli-server' && $previewPath !== '/' && is_file($previewStaticFile)) {
    return false;
}

function previewUrl(string $environmentName, string $fallback): string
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

function previewEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$operationsUrl = previewUrl(
    'ISKCON_WIX_PREVIEW_OPERATIONS_URL',
    'http://iskcon-round-rock-crm.ddev.site:8085/?embed=wix'
);
$intakeUrl = previewUrl(
    'ISKCON_WIX_PREVIEW_INTAKE_URL',
    'http://iskcon-round-rock-crm.ddev.site:8081/join?embed=wix&source=https%3A%2F%2Fwww.roundrockiskcon.com%2Fcontact-us'
);

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; base-uri 'none'; frame-src http://iskcon-round-rock-crm.ddev.site:8081 http://iskcon-round-rock-crm.ddev.site:8085 https://join.roundrockiskcon.com https://community.roundrockiskcon.com; img-src 'self'; style-src 'self'; form-action 'none'; frame-ancestors 'none'");
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="description" content="Local Phase 10 preview of the ISKCON of Round Rock Wix integration.">
  <title>Website integration preview | ISKCON of Round Rock</title>
  <link rel="stylesheet" href="/assets/wix-preview.css">
</head>
<body>
  <div class="preview-banner" role="status">
    Phase 10 local preview · This has not changed the live Wix website
  </div>
  <header class="site-header">
    <a class="brand" href="#top" aria-label="ISKCON of Round Rock preview home">
      <span class="brand-mark" aria-hidden="true">ॐ</span>
      <span>ISKCON of Round Rock<small>Hare Krishna Temple</small></span>
    </a>
    <nav aria-label="Preview navigation">
      <a href="#programs">Programs</a>
      <a href="#connect">Stay connected</a>
      <a href="#launch">Launch checks</a>
    </nav>
  </header>
  <main id="top">
    <section class="hero">
      <p class="eyebrow">A current, connected temple website</p>
      <h1>One approved update can serve the website and the temple team.</h1>
      <p>Published programs, festivals, seva opportunities, campaigns, registrations, and inquiries come from Temple Operations. The private member directory and staff tools remain inside ChurchCRM.</p>
      <div class="hero-actions">
        <a class="button" href="#programs">View the integration</a>
        <a class="button secondary" href="#connect">Preview signup</a>
      </div>
    </section>

    <section class="boundary" aria-label="Privacy boundary">
      <article><strong>Public website</strong><span>Approved events, programs, seva, campaigns, and forms</span></article>
      <article><strong>Temple Operations</strong><span>Nominated teams review and publish current information</span></article>
      <article><strong>Private ChurchCRM</strong><span>Contacts, families, finances, notes, and staff permissions</span></article>
    </section>

    <section id="programs" class="embed-section">
      <div class="section-heading">
        <p class="eyebrow">Live public component</p>
        <h2>Programs, seva, support, and contact</h2>
        <p>This framed preview is the same public information coordinators manage from the new ChurchCRM Operations page.</p>
      </div>
      <iframe
        class="operations-frame"
        src="<?= previewEscape($operationsUrl) ?>"
        title="ISKCON of Round Rock public Temple Operations"
        loading="eager"
        sandbox="allow-forms allow-same-origin"
      ></iframe>
    </section>

    <section id="connect" class="embed-section connect-grid">
      <div class="section-heading">
        <p class="eyebrow">Safe contact intake</p>
        <h2>Stay connected</h2>
        <p>Visitors select email and WhatsApp permission independently. Every submission goes to nominated review before it can become a ChurchCRM contact.</p>
        <ul>
          <li>No public access to ChurchCRM</li>
          <li>No automatic subscription or member login</li>
          <li>Source page and privacy-notice version retained</li>
        </ul>
      </div>
      <iframe
        class="intake-frame"
        src="<?= previewEscape($intakeUrl) ?>"
        title="ISKCON of Round Rock stay connected form"
        loading="lazy"
        sandbox="allow-forms allow-same-origin"
      ></iframe>
    </section>

    <section id="launch" class="launch-card">
      <p class="eyebrow">Required before publishing</p>
      <h2>Live-site review gate</h2>
      <div class="check-grid">
        <p><strong>Content:</strong> replace stale event listings and reconcile Sunday Feast times.</p>
        <p><strong>Contact:</strong> correct the footer typo to iskconofroundrock@gmail.com.</p>
        <p><strong>Privacy:</strong> approve consent, retention, correction, and deletion wording.</p>
        <p><strong>Safety:</strong> approve child registration, waiver, pickup, and photo language.</p>
        <p><strong>Hosting:</strong> activate trusted HTTPS for the public intake and community addresses.</p>
        <p><strong>Acceptance:</strong> test keyboard, mobile, forms, review, backups, and access removal.</p>
      </div>
    </section>
  </main>
  <footer>
    <strong>ISKCON of Round Rock</strong>
    <span>4305 Sam Bass Road, Round Rock, TX 78681</span>
    <span>iskconofroundrock@gmail.com</span>
  </footer>
</body>
</html>
