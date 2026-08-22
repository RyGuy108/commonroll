<?php

declare(strict_types=1);

namespace Iskcon\TempleOperations;

/** @param scalar|null $value */
function escape(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function publicRoute(string $path, bool $embedded): string
{
    if (!$embedded) {
        return $path;
    }
    $fragment = '';
    if (str_contains($path, '#')) {
        [$path, $fragment] = explode('#', $path, 2);
        $fragment = '#' . $fragment;
    }

    return $path . (str_contains($path, '?') ? '&' : '?') . 'embed=wix' . $fragment;
}

function statusLabel(string $status): string
{
    return ucwords(str_replace(['_', '-'], ' ', $status));
}

/** @param string[] $roles */
function renderLayout(string $title, string $body, string $area, array $roles = [], bool $embedded = false): string
{
    $nav = '<a class="brand" href="/"><span class="brand-mark">ॐ</span><span>ISKCON of Round Rock<small>Temple Operations</small></span></a>';
    if ($area === 'staff') {
        $nav .= '<nav aria-label="Temple Operations"><a href="/staff">Operations</a><a href="/">Public view</a>'
            . '<a href="/api/v1/site-feed">Website feed</a></nav>';
    } elseif ($area === 'member') {
        $nav .= '<nav aria-label="Member portal"><a href="/member">My temple</a><a href="/">Programs</a></nav>';
    } else {
        $nav .= '<nav aria-label="Public"><a href="#programs">Programs</a><a href="#seva">Seva</a>'
            . '<a href="#support">Support</a><a href="#contact">Contact</a></nav>';
    }
    $roleLabels = array_map(static fn (string $role): string => statusLabel($role), $roles);
    $roleMeta = $roles === [] ? '' : '<p class="role-line">Access: ' . escape(implode(' · ', $roleLabels)) . '</p>';
    return '<!doctype html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="color-scheme" content="light"><title>' . escape($title) . '</title>'
        . '<link rel="stylesheet" href="/assets/temple-operations.css"></head><body' . ($embedded ? ' class="is-embedded"' : '') . '>'
        . '<header class="site-header"><div class="header-inner">' . $nav . '</div></header>'
        . '<main>' . $roleMeta . $body . '</main>'
        . '<footer><p>ISKCON of Round Rock · Temple Operations</p><p class="muted">The private member directory remains in the secured CRM.</p></footer>'
        . '</body></html>';
}

/** @param array<int, array<string, mixed>> $records */
function renderPublicHome(array $records, string $csrf, ?string $notice = null, bool $embedded = false): string
{
    $events = publicRecords($records, ['event', 'program'], ['published']);
    $shifts = publicRecords($records, ['volunteer_shift'], ['open']);
    $campaigns = publicRecords($records, ['fundraising_campaign'], ['published']);
    $updates = publicRecords($records, ['site_content'], ['published']);
    $pledges = publicRecords($records, ['pledge'], ['received', 'receipted']);
    $body = '<section class="hero"><div><p class="eyebrow">One source of truth for temple activities</p>'
        . '<h1>Connect, learn, and offer seva</h1><p>See current programs and festivals, register your family, volunteer, or send the temple a question.</p>'
        . '<div class="hero-actions"><a class="button" href="#programs">Explore programs</a><a class="button secondary" href="#contact">Contact the temple</a></div>'
        . '</div><div class="hero-symbol" aria-hidden="true">हरे कृष्ण</div></section>';
    if ($notice !== null) {
        $body .= '<div class="notice success" role="status">' . escape($notice) . '</div>';
    }
    if ($updates !== []) {
        $body .= '<section><div class="section-heading"><p class="eyebrow">Temple updates</p><h2>What is happening now</h2></div><div class="card-grid">';
        foreach ($updates as $record) {
            $data = $record['data'];
            $body .= '<article class="card accent"><span class="pill">' . escape(statusLabel((string) $data['contentType'])) . '</span>'
                . '<h3>' . escape($data['title']) . '</h3><p>' . nl2br(escape($data['summary']), false) . '</p>';
            if (($data['linkUrl'] ?? '') !== '') {
                $body .= '<a href="' . escape($data['linkUrl']) . '" rel="noopener noreferrer">Learn more</a>';
            }
            $body .= '</article>';
        }
        $body .= '</div></section>';
    }
    $body .= '<section id="programs"><div class="section-heading"><p class="eyebrow">Festivals, classes, and community</p><h2>Programs and events</h2></div>';
    if ($events === []) {
        $body .= renderEmpty('No programs are published yet', 'Nominated coordinators can prepare the current Sunday Feast, Gopal Vidya, Govinda Vidya, Gauranga Vidya, course, and festival schedule in Temple Operations.');
    } else {
        $body .= '<div class="card-grid">';
        foreach ($events as $record) {
            $data = $record['data'];
            $details = $record['kind'] === 'event'
                ? trim((string) ($data['recurrence'] ?: formatDateTime((string) $data['startAt'])))
                : trim((string) $data['schedule']);
            $body .= '<article class="card"><span class="pill">' . ($record['kind'] === 'event' ? 'Festival or event' : 'Class or program') . '</span>'
                . '<h3>' . escape($data['title']) . '</h3><p>' . nl2br(escape($data['summary']), false) . '</p>'
                . '<dl><div><dt>When</dt><dd>' . escape($details) . '</dd></div><div><dt>Where</dt><dd>' . escape($data['location']) . '</dd></div></dl>'
                . '<a class="button" href="' . escape(publicRoute('/register?offering=' . rawurlencode((string) $record['id']), $embedded)) . '">Register</a></article>';
        }
        $body .= '</div>';
    }
    $body .= '</section><section id="seva"><div class="section-heading"><p class="eyebrow">Volunteer service</p><h2>Offer seva</h2></div>';
    if ($shifts === []) {
        $body .= renderEmpty('No seva shifts are open right now', 'Please check again as festivals and temple activities are scheduled.');
    } else {
        $body .= '<div class="card-grid">';
        foreach ($shifts as $record) {
            $data = $record['data'];
            $body .= '<article class="card"><span class="pill">' . escape($data['skill'] ?: 'Temple seva') . '</span>'
                . '<h3>' . escape($data['title']) . '</h3><p>' . escape(formatDateTime((string) $data['startAt'])) . ' · ' . escape($data['location']) . '</p>'
                . '<p>' . escape($data['capacity']) . ' volunteer spaces</p><a class="button" href="' . escape(publicRoute('/volunteer?shift=' . rawurlencode((string) $record['id']), $embedded)) . '">Volunteer</a></article>';
        }
        $body .= '</div>';
    }
    $body .= '</section><section id="support"><div class="section-heading"><p class="eyebrow">Support temple service</p><h2>Seva campaigns</h2></div>';
    if ($campaigns === []) {
        $body .= renderEmpty('No public seva campaign is active', 'Temple administrators can publish approved campaigns when they are ready.');
    } else {
        $body .= '<div class="card-grid">';
        foreach ($campaigns as $record) {
            $data = $record['data'];
            $goal = (float) ($data['goal'] ?? 0) > 0 ? 'Goal: $' . number_format((float) $data['goal'], 2) : 'Open seva campaign';
            $body .= '<article class="card"><span class="pill">' . escape($goal) . '</span><h3>' . escape($data['title']) . '</h3>'
                . '<p>' . nl2br(escape($data['summary']), false) . '</p><p class="muted">Accepted: ' . escape($data['allowedMethods']) . '</p>'
                . '<a class="button" href="' . escape(publicRoute('/pledge?campaign=' . rawurlencode((string) $record['id']), $embedded)) . '">Record a pledge</a></article>';
        }
        $body .= '</div>';
    }
    $donorWall = donorWallEntries($campaigns, $pledges);
    if ($donorWall !== []) {
        $body .= '<div class="donor-wall"><h3>With gratitude</h3><p>Supporters who chose public recognition at or above the campaign threshold.</p><ul>';
        foreach ($donorWall as $entry) {
            $body .= '<li><strong>' . escape($entry['name']) . '</strong><span>' . escape($entry['campaign']) . '</span></li>';
        }
        $body .= '</ul></div>';
    }
    $body .= '</section><section id="contact"><div class="section-heading"><p class="eyebrow">Questions and follow-up</p><h2>Contact the temple</h2></div>'
        . '<form class="form-card" method="post" action="' . escape(publicRoute('/submit', $embedded)) . '"><input type="hidden" name="csrf_token" value="' . escape($csrf) . '">'
        . '<input type="hidden" name="kind" value="inquiry"><input type="hidden" name="status" value="new">'
        . '<div class="field-grid"><label>Name<input name="name" maxlength="120" required autocomplete="name"></label>'
        . '<label>Email<input type="email" name="email" maxlength="254" autocomplete="email"></label>'
        . '<label>Phone<input name="phone" maxlength="40" autocomplete="tel"></label>'
        . '<label>Topic<select name="category"><option value="general">General</option><option value="visit">First visit</option><option value="class">Class or program</option><option value="festival">Festival</option><option value="seva">Seva</option><option value="donation">Donation</option><option value="devotee-care">Devotee care</option></select></label></div>'
        . '<label>Subject<input name="subject" maxlength="160" required></label><label>Message<textarea name="message" maxlength="2000" required></textarea></label>'
        . '<label class="honeypot" aria-hidden="true">Website<input name="website" tabindex="-1" autocomplete="off"></label>'
        . '<button type="submit">Send inquiry</button><p class="form-note">This creates a private follow-up item for nominated temple staff.</p></form></section>';
    return renderLayout('ISKCON of Round Rock Temple Operations', $body, 'public', [], $embedded);
}

/** @param array<int, array<string, mixed>> $records
 *  @param array<string, mixed> $identity
 */
function renderStaffDashboard(array $records, array $identity, string $csrf, ?string $notice = null, ?array $errors = null): string
{
    $roles = is_array($identity['roles'] ?? null) ? $identity['roles'] : [];
    return renderLayout(
        'Temple Operations',
        renderStaffBody($records, $identity, $csrf, $notice, $errors),
        'staff',
        $roles
    );
}

/** @param array<int, array<string, mixed>> $records
 *  @param array<string, mixed> $identity
 *  @param array<string, mixed> $routes
 */
function renderStaffBody(
    array $records,
    array $identity,
    string $csrf,
    ?string $notice = null,
    ?array $errors = null,
    array $routes = []
): string {
    $routes = array_merge([
        'member' => '/member',
        'public' => '/',
        'create' => '/staff/records',
        'update' => '/staff/records/update',
        'templates' => '/staff/templates',
        'finance' => [],
    ], $routes);
    $roles = is_array($identity['roles'] ?? null) ? $identity['roles'] : [];
    $definitions = recordDefinitions();
    $summary = reportSummary($records);
    $body = '<div class="iskcon-ops-workspace"><section class="dashboard-head"><div><p class="eyebrow">Nominated staff workspace</p><h1>Temple Operations</h1>'
        . '<p>Welcome, ' . escape($identity['name'] ?: 'temple coordinator') . '. Manage the operational information that should stay current across the website and temple teams.</p></div>'
        . '<div class="hero-actions"><a class="button secondary" href="' . escape($routes['member']) . '">View my member portal</a>'
        . '<a class="button secondary" href="' . escape($routes['public']) . '">View public page</a></div></section>';
    if ($notice !== null) {
        $body .= '<div class="notice success" role="status">' . escape($notice) . '</div>';
    }
    if ($errors !== null && $errors !== []) {
        $body .= '<div class="notice error" role="alert"><strong>Please correct the following:</strong><ul>';
        foreach ($errors as $error) {
            $body .= '<li>' . escape($error) . '</li>';
        }
        $body .= '</ul></div>';
    }
    $body .= '<section class="metric-grid" aria-label="Temple operations summary">'
        . metric('Published offerings', $summary['publishedOfferings'], 'events and programs')
        . metric('Pending registrations', $summary['pendingRegistrations'], 'need program review')
        . metric('Open seva shifts', $summary['openSevaShifts'], 'accepting volunteers')
        . metric('Unassigned inquiries', $summary['unassignedInquiries'], 'need follow-up')
        . metric('Active campaigns', $summary['activeCampaigns'], 'public seva campaigns')
        . metric('Received', '$' . number_format((float) $summary['receivedContributions'], 2), 'recorded contributions')
        . '</section>';
    if (is_array($routes['finance']) && $routes['finance'] !== [] && (in_array('finance', $roles, true) || in_array('admin', $roles, true))) {
        $body .= '<section class="finance-bridge"><div><p class="eyebrow">One contribution workflow</p><h2>Seva Contributions</h2>'
            . '<p>Manage public campaigns here, then use the established ChurchCRM finance records for payments, deposits, funds, statements, and accounting reports.</p></div><div class="finance-links">';
        foreach ($routes['finance'] as $label => $url) {
            $body .= '<a class="finance-link" href="' . escape($url) . '">' . escape($label) . '</a>';
        }
        $body .= '</div></section>';
    }
    if (in_array('admin', $roles, true)) {
        $body .= '<section class="starter"><div><h2>Website starter set</h2><p>Create draft records for the Sunday Love Feast, Gopal Vidya, Govinda Vidya, Gauranga Vidya, Bhagavad-gita course, Bharatanatyam classes, temple renovation seva, and Janmashtami publishing checklist. Nothing is published automatically.</p></div>'
            . '<form method="post" action="' . escape($routes['templates']) . '"><input type="hidden" name="csrf_token" value="' . escape($csrf) . '"><button type="submit">Add missing drafts</button></form></section>';
    }
    $createKinds = ['event', 'program', 'class_update', 'volunteer_shift', 'fundraising_campaign', 'site_content'];
    $body .= '<section><div class="section-heading"><p class="eyebrow">Create and publish</p><h2>Operational source of truth</h2></div><div class="accordion-grid">';
    foreach ($createKinds as $kind) {
        if (!canManageKind($roles, $kind)) {
            continue;
        }
        $body .= '<details class="form-panel"><summary>' . escape($definitions[$kind]['label']) . '</summary>'
            . renderRecordForm($kind, $csrf, (string) $routes['create']) . '</details>';
    }
    $body .= '</div></section><section><div class="section-heading"><p class="eyebrow">Queues and follow-up</p><h2>Current operational records</h2></div>';
    foreach ($definitions as $kind => $definition) {
        if (!canManageKind($roles, $kind)) {
            continue;
        }
        $kindRecords = array_values(array_filter($records, static fn (array $record): bool => ($record['kind'] ?? '') === $kind));
        $body .= '<details class="records-panel"' . (in_array($kind, ['registration', 'inquiry'], true) ? ' open' : '') . '><summary><span>'
            . escape($definition['plural']) . '</span><span class="count">' . count($kindRecords) . '</span></summary>';
        if ($kindRecords === []) {
            $body .= renderEmpty('Nothing in this queue', 'New or published records will appear here.');
        } else {
            $body .= '<div class="table-wrap"><table><thead><tr><th>Record</th><th>Details</th><th>Status</th><th>Follow-up</th></tr></thead><tbody>';
            foreach ($kindRecords as $record) {
                $body .= renderStaffRecordRow($record, $definition, $csrf, $records, (string) $routes['update']);
            }
            $body .= '</tbody></table></div>';
        }
        $body .= '</details>';
    }
    return $body . '</section></div>';
}

/** @param array<int, array<string, mixed>> $records
 *  @param array<string, mixed> $identity
 */
function renderMemberDashboard(
    array $records,
    array $identity,
    string $csrf,
    ?string $notice = null,
    ?array $errors = null
): string
{
    return renderLayout('My temple', renderMemberBody($records, $identity, '/', $csrf, $notice, $errors), 'member');
}

/** @param array<int, array<string, mixed>> $records
 *  @param array<string, mixed> $identity
 */
function renderMemberBody(
    array $records,
    array $identity,
    string $publicUrl = '/',
    string $csrf = '',
    ?string $notice = null,
    ?array $errors = null,
    array $routes = []
): string
{
    $routes = array_merge([
        'familyCreate' => '/member/family/invitations',
        'familyRespond' => '/member/family/respond',
    ], $routes);
    $personId = (int) ($identity['sub'] ?? 0);
    $memberEmail = normalizeEmail($identity['email'] ?? '') ?? '';
    $linked = array_values(array_filter($records, static function (array $record) use ($personId): bool {
        $data = is_array($record['data'] ?? null) ? $record['data'] : [];
        return in_array($record['kind'] ?? '', ['registration', 'volunteer_signup', 'pledge'], true)
            && (int) ($data['crmPersonId'] ?? 0) === $personId;
    }));
    $registeredProgramIds = [];
    foreach ($linked as $record) {
        if (
            ($record['kind'] ?? '') === 'registration'
            && ($record['data']['status'] ?? '') !== 'cancelled'
            && is_string($record['data']['offeringId'] ?? null)
        ) {
            $registeredProgramIds[$record['data']['offeringId']] = true;
        }
    }
    $classUpdates = array_values(array_filter($records, static function (array $record) use ($registeredProgramIds): bool {
        return ($record['kind'] ?? '') === 'class_update'
            && ($record['data']['status'] ?? '') === 'published'
            && isset($registeredProgramIds[(string) ($record['data']['programId'] ?? '')]);
    }));
    $familyRequests = array_values(array_filter($records, static function (array $record) use ($personId, $memberEmail): bool {
        if (($record['kind'] ?? '') !== 'family_link_request' || !is_array($record['data'] ?? null)) {
            return false;
        }
        $data = $record['data'];
        return (int) ($data['requesterCrmPersonId'] ?? 0) === $personId
            || ($memberEmail !== '' && hash_equals((string) ($data['inviteeEmail'] ?? ''), $memberEmail));
    }));
    $approvedFamily = array_values(array_filter(
        $familyRequests,
        static fn (array $record): bool => ($record['data']['status'] ?? '') === 'approved'
    ));
    $incoming = array_values(array_filter($familyRequests, static function (array $record) use ($personId, $memberEmail): bool {
        $data = $record['data'];
        return ($data['status'] ?? '') === 'pending_member'
            && (int) ($data['requesterCrmPersonId'] ?? 0) !== $personId
            && $memberEmail !== ''
            && hash_equals((string) ($data['inviteeEmail'] ?? ''), $memberEmail);
    }));
    $outgoing = array_values(array_filter($familyRequests, static function (array $record) use ($personId): bool {
        return (int) ($record['data']['requesterCrmPersonId'] ?? 0) === $personId
            && in_array($record['data']['status'] ?? '', ['pending_member', 'pending_staff'], true);
    }));
    $body = '<div class="iskcon-ops-workspace"><section class="dashboard-head"><div><p class="eyebrow">Member portal</p><h1>Hare Krishna, ' . escape($identity['name'] ?: 'welcome') . '</h1>'
        . '<p>Your household group, class updates, registrations, seva assignments, and contribution acknowledgements appear here. This page is separate from nominated staff administration.</p></div>'
        . '<a class="button" href="' . escape($publicUrl) . '">Browse current programs</a></section>';
    if ($notice !== null) {
        $body .= '<div class="notice success" role="status">' . escape($notice) . '</div>';
    }
    if ($errors !== null && $errors !== []) {
        $body .= '<div class="notice error" role="alert"><strong>The request was not changed:</strong><ul>';
        foreach ($errors as $error) {
            $body .= '<li>' . escape($error) . '</li>';
        }
        $body .= '</ul></div>';
    }

    $body .= '<section><div class="section-heading"><p class="eyebrow">Mutual consent and staff review</p><h2>My household group</h2></div>'
        . '<div class="notice"><strong>Protected family linking:</strong> invitations work only between existing adult member accounts. The invited person must accept while signed in, then a nominated devotee-care coordinator reviews the link. Children and guardianship changes stay with staff and are never self-approved.</div>';
    if ($approvedFamily === []) {
        $body .= renderEmpty('No approved household connections yet', 'Invite an adult family member with their own CRM account. Nothing is linked until both members and nominated staff approve it.');
    } else {
        $body .= '<div class="card-grid">';
        foreach ($approvedFamily as $record) {
            $data = $record['data'];
            $requesterIsCurrent = (int) ($data['requesterCrmPersonId'] ?? 0) === $personId;
            $otherName = $requesterIsCurrent ? ($data['inviteeName'] ?? 'Family member') : ($data['requesterName'] ?? 'Family member');
            $body .= '<article class="card accent"><span class="pill">Approved household</span><h3>' . escape($otherName) . '</h3><p>' . escape(statusLabel((string) ($data['relationship'] ?? 'family'))) . '</p><p class="muted">Both member accounts consented and nominated staff approved this connection.</p></article>';
        }
        $body .= '</div>';
    }
    if ($incoming !== []) {
        $body .= '<h3>Invitations awaiting your decision</h3><div class="card-grid">';
        foreach ($incoming as $record) {
            $data = $record['data'];
            $body .= '<article class="card"><span class="pill">Your approval needed</span><h3>' . escape($data['requesterName'] ?? 'A member') . '</h3><p>Relationship: ' . escape(statusLabel((string) ($data['relationship'] ?? 'other'))) . '</p>';
            if (($data['note'] ?? '') !== '') {
                $body .= '<p>' . escape($data['note']) . '</p>';
            }
            $body .= '<div class="hero-actions"><form method="post" action="' . escape($routes['familyRespond']) . '"><input type="hidden" name="csrf_token" value="' . escape($csrf) . '"><input type="hidden" name="id" value="' . escape($record['id']) . '"><input type="hidden" name="decision" value="accept"><button type="submit">Accept for staff review</button></form>'
                . '<form method="post" action="' . escape($routes['familyRespond']) . '"><input type="hidden" name="csrf_token" value="' . escape($csrf) . '"><input type="hidden" name="id" value="' . escape($record['id']) . '"><input type="hidden" name="decision" value="decline"><button class="secondary-action" type="submit">Decline</button></form></div></article>';
        }
        $body .= '</div>';
    }
    if ($outgoing !== []) {
        $body .= '<h3>Invitations you sent</h3><div class="card-grid">';
        foreach ($outgoing as $record) {
            $data = $record['data'];
            $inviteeName = (string) ($data['inviteeName'] ?? '');
            $body .= '<article class="card"><span class="pill">' . escape(statusLabel((string) $data['status'])) . '</span><h3>' . escape($inviteeName !== '' ? $inviteeName : 'Invited family member') . '</h3><p>' . escape(statusLabel((string) $data['relationship'])) . '</p><form method="post" action="' . escape($routes['familyRespond']) . '"><input type="hidden" name="csrf_token" value="' . escape($csrf) . '"><input type="hidden" name="id" value="' . escape($record['id']) . '"><input type="hidden" name="decision" value="cancel"><button class="secondary-action" type="submit">Cancel request</button></form></article>';
        }
        $body .= '</div>';
    }
    if ($csrf !== '') {
        $disabled = $memberEmail === '' ? ' disabled' : '';
        $body .= '<details class="form-panel household-invite" open><summary>Invite an adult family member</summary>';
        if ($memberEmail === '') {
            $body .= '<div class="notice">Add and verify an email address on your member profile before sending a household invitation.</div>';
        }
        $body .= '<form class="record-form" method="post" action="' . escape($routes['familyCreate']) . '"><input type="hidden" name="csrf_token" value="' . escape($csrf) . '"><div class="field-grid">'
            . '<label>Family member account email<input type="email" name="inviteeEmail" maxlength="254" autocomplete="email" required' . $disabled . '></label>'
            . '<label>Relationship<select name="relationship" required><option value="spouse">Spouse</option><option value="parent">Parent</option><option value="adult-child">Adult child</option><option value="sibling">Sibling</option><option value="guardian">Guardian</option><option value="other">Other</option></select></label>'
            . '<label class="wide">Optional note<textarea name="note" maxlength="500"></textarea></label>'
            . '<label class="check"><input type="checkbox" name="adultAccountConfirmed" required' . $disabled . '> I confirm both people use their own adult member accounts. I understand this request still requires the other member’s consent and staff review.</label></div>'
            . '<button type="submit"' . $disabled . '>Send secure invitation</button></form></details>';
    }
    $body .= '</section>';

    $body .= '<section><div class="section-heading"><p class="eyebrow">Only for your linked classes</p><h2>Class updates</h2></div>';
    if ($classUpdates === []) {
        $body .= renderEmpty('No class updates for you', 'Published teacher announcements, assignments, schedule changes, and resources appear here after your registration is linked.');
    } else {
        $body .= '<div class="card-grid">';
        foreach ($classUpdates as $record) {
            $data = $record['data'];
            $body .= '<article class="card accent"><span class="pill">' . escape(statusLabel((string) ($data['updateType'] ?? 'announcement'))) . '</span><h3>' . escape($data['title']) . '</h3><p><strong>' . escape($data['programTitle']) . '</strong></p><p>' . nl2br(escape($data['summary']), false) . '</p>';
            if (($data['dueOn'] ?? '') !== '') {
                $body .= '<p>Due: ' . escape($data['dueOn']) . '</p>';
            }
            if (($data['resourceUrl'] ?? '') !== '') {
                $body .= '<a href="' . escape($data['resourceUrl']) . '" rel="noopener noreferrer">Open approved resource</a>';
            }
            $body .= '</article>';
        }
        $body .= '</div>';
    }
    $body .= '</section><section><div class="section-heading"><p class="eyebrow">Your temple activity</p><h2>Registrations, seva, and contributions</h2></div>';
    if ($linked === []) {
        $body .= renderEmpty('No linked activity yet', 'After a nominated coordinator matches a registration, seva signup, or pledge to your CRM person record, it will appear here.');
    } else {
        $body .= '<div class="card-grid">';
        foreach ($linked as $record) {
            $data = $record['data'];
            $title = $data['offeringTitle'] ?? $data['shiftTitle'] ?? $data['campaignTitle'] ?? 'Temple activity';
            $body .= '<article class="card"><span class="pill">' . escape(statusLabel((string) $record['kind'])) . '</span><h3>' . escape($title) . '</h3>'
                . '<p>Status: <strong>' . escape(statusLabel((string) ($data['status'] ?? ''))) . '</strong></p>';
            if ($record['kind'] === 'pledge') {
                $body .= '<p>$' . escape(number_format((float) ($data['amount'] ?? 0), 2)) . ' ' . escape($data['currency'] ?? 'USD') . '</p>';
            }
            if ($record['kind'] === 'volunteer_signup' && (float) ($data['hours'] ?? 0) > 0) {
                $body .= '<p>' . escape($data['hours']) . ' seva hours recorded</p>';
            }
            $body .= '</article>';
        }
        $body .= '</div>';
    }
    return $body . '</section></div>';
}

/** @param array<string, mixed> $offering */
function renderRegistrationForm(array $offering, string $csrf, ?array $errors = null, bool $embedded = false): string
{
    $data = $offering['data'];
    $body = '<section class="narrow"><p class="eyebrow">Program registration</p><h1>' . escape($data['title']) . '</h1><p>' . nl2br(escape($data['summary']), false) . '</p>'
        . renderErrors($errors) . '<form class="form-card" method="post" action="' . escape(publicRoute('/submit', $embedded)) . '">'
        . '<input type="hidden" name="csrf_token" value="' . escape($csrf) . '"><input type="hidden" name="kind" value="registration">'
        . '<input type="hidden" name="offeringId" value="' . escape($offering['id']) . '"><input type="hidden" name="offeringTitle" value="' . escape($data['title']) . '"><input type="hidden" name="status" value="submitted">'
        . '<div class="field-grid"><label>Participant name<input name="participantName" maxlength="120" required autocomplete="name"></label><label>Birth date<input type="date" name="birthDate"></label>'
        . '<label>Parent or guardian<input name="guardianName" maxlength="120"></label><label>Email<input type="email" name="email" maxlength="254" required autocomplete="email"></label>'
        . '<label>Phone<input name="phone" maxlength="40" required autocomplete="tel"></label><label>Emergency contact<input name="emergencyContact" maxlength="180" required></label></div>'
        . '<label>Allergies, dietary, or accessibility needs<textarea name="allergies" maxlength="600"></textarea></label><label>Authorized pickup people<textarea name="pickupAuthorized" maxlength="600"></textarea></label>'
        . '<label class="check"><input type="checkbox" name="waiverAccepted" required> I acknowledge that the temple must approve the final program waiver and safety wording before launch.</label>'
        . '<label class="check"><input type="checkbox" name="photoConsent"> I consent to appropriate event or class photos.</label>'
        . '<label class="honeypot" aria-hidden="true">Website<input name="website" tabindex="-1" autocomplete="off"></label><button type="submit">Submit registration</button>'
        . '<p class="form-note">A nominated program coordinator will confirm enrollment or waitlist status.</p></form></section>';
    return renderLayout('Register for ' . (string) $data['title'], $body, 'public', [], $embedded);
}

/** @param array<string, mixed> $shift */
function renderVolunteerForm(array $shift, string $csrf, ?array $errors = null, bool $embedded = false): string
{
    $data = $shift['data'];
    $body = '<section class="narrow"><p class="eyebrow">Offer seva</p><h1>' . escape($data['title']) . '</h1><p>' . escape(formatDateTime((string) $data['startAt'])) . ' · ' . escape($data['location']) . '</p>'
        . renderErrors($errors) . '<form class="form-card" method="post" action="' . escape(publicRoute('/submit', $embedded)) . '"><input type="hidden" name="csrf_token" value="' . escape($csrf) . '">'
        . '<input type="hidden" name="kind" value="volunteer_signup"><input type="hidden" name="shiftId" value="' . escape($shift['id']) . '"><input type="hidden" name="shiftTitle" value="' . escape($data['title']) . '"><input type="hidden" name="status" value="requested">'
        . '<div class="field-grid"><label>Name<input name="name" maxlength="120" required autocomplete="name"></label><label>Email<input type="email" name="email" maxlength="254" required autocomplete="email"></label><label>Phone<input name="phone" maxlength="40" required autocomplete="tel"></label></div>'
        . '<label>Skills, availability, or notes<textarea name="skills" maxlength="600"></textarea></label><label class="honeypot" aria-hidden="true">Website<input name="website" tabindex="-1" autocomplete="off"></label>'
        . '<button type="submit">Request this seva shift</button><p class="form-note">A nominated volunteer coordinator will confirm the assignment.</p></form></section>';
    return renderLayout('Offer seva', $body, 'public', [], $embedded);
}

/** @param array<string, mixed> $campaign */
function renderPledgeForm(array $campaign, string $csrf, ?array $errors = null, bool $embedded = false): string
{
    $data = $campaign['data'];
    $body = '<section class="narrow"><p class="eyebrow">Seva pledge</p><h1>' . escape($data['title']) . '</h1><p>' . nl2br(escape($data['summary']), false) . '</p>'
        . '<div class="notice">This form records an intention or contribution reference only. It never collects card or bank credentials.</div>'
        . renderErrors($errors) . '<form class="form-card" method="post" action="' . escape(publicRoute('/submit', $embedded)) . '"><input type="hidden" name="csrf_token" value="' . escape($csrf) . '">'
        . '<input type="hidden" name="kind" value="pledge"><input type="hidden" name="campaignId" value="' . escape($campaign['id']) . '"><input type="hidden" name="campaignTitle" value="' . escape($data['title']) . '"><input type="hidden" name="currency" value="USD"><input type="hidden" name="status" value="pledged">'
        . '<div class="field-grid"><label>Name<input name="name" maxlength="120" required autocomplete="name"></label><label>Email<input type="email" name="email" maxlength="254" required autocomplete="email"></label>'
        . '<label>Amount (USD)<input type="number" name="amount" min="0.01" max="100000000" step="0.01" required></label><label>Method<select name="paymentMethod"><option>PayPal</option><option>Zelle</option><option>Venmo</option><option>Check</option><option>Corporate match</option><option>Other</option></select></label></div>'
        . '<label class="check"><input type="checkbox" name="corporateMatch"> I am requesting or exploring a corporate match.</label><label class="check"><input type="checkbox" name="donorWallConsent"> I consent to having my name listed on the public donor wall if the approved threshold is met.</label>'
        . '<label class="honeypot" aria-hidden="true">Website<input name="website" tabindex="-1" autocomplete="off"></label><button type="submit">Record pledge</button></form></section>';
    return renderLayout('Support ' . (string) $data['title'], $body, 'public', [], $embedded);
}

/** @param array<string, mixed> $definition */
/** @param array<int, array<string, mixed>> $allRecords */
function renderStaffRecordRow(array $record, array $definition, string $csrf, array $allRecords, string $updateAction = '/staff/records/update'): string
{
    $data = $record['data'];
    $title = $data['title'] ?? $data['offeringTitle'] ?? $data['shiftTitle'] ?? $data['campaignTitle']
        ?? $data['subject'] ?? $data['memberName'] ?? $data['name'] ?? $record['id'];
    $details = [];
    foreach (['participantName', 'name', 'email', 'phone', 'schedule', 'startAt', 'eventName', 'category', 'amount', 'paymentMethod'] as $field) {
        if (($data[$field] ?? '') !== '' && $data[$field] !== null) {
            $value = $field === 'startAt' ? formatDateTime((string) $data[$field]) : (string) $data[$field];
            $details[] = statusLabel($field) . ': ' . $value;
        }
    }
    $relatedSummary = relatedRecordSummary($record, $allRecords);
    if ($relatedSummary !== '') {
        $details[] = $relatedSummary;
    }
    $expandedFields = match ($record['kind']) {
        'registration' => ['guardianName', 'birthDate', 'emergencyContact', 'allergies', 'pickupAuthorized', 'waiverAccepted', 'photoConsent'],
        'volunteer_signup' => ['skills', 'hours'],
        'inquiry' => ['message', 'assignee', 'followUpOn', 'privateNotes'],
        'pledge' => ['corporateMatch', 'donorWallConsent', 'receiptReference'],
        'event' => ['summary', 'recurrence', 'capacity', 'parkingNotes', 'prasadamPlan'],
        'program' => ['summary', 'learningTrack', 'ageRange', 'term', 'instructor', 'resourceUrl', 'capacity', 'waitlistEnabled'],
        'class_update' => ['programId', 'programTitle', 'summary', 'updateType', 'dueOn', 'resourceUrl'],
        'family_link_request' => ['requesterName', 'requesterCrmPersonId', 'requesterEmail', 'inviteeName', 'inviteeCrmPersonId', 'inviteeEmail', 'relationship', 'note', 'adultAccountConfirmed', 'respondedAt', 'staffNotes'],
        'member_preference' => ['crmPersonId', 'classReminders', 'eventReminders', 'sevaReminders', 'householdUpdates'],
        'member_service_request' => ['crmPersonId', 'memberEmail', 'requestType', 'details', 'privateNotes'],
        'volunteer_shift' => ['eventName', 'skill', 'capacity', 'endAt'],
        'fundraising_campaign' => ['summary', 'goal', 'allowedMethods', 'donorWallThreshold'],
        'site_content' => ['summary', 'contentType', 'linkUrl', 'publishStart', 'publishEnd'],
        default => [],
    };
    $expanded = '';
    foreach ($expandedFields as $field) {
        $value = $data[$field] ?? null;
        if (is_bool($value)) {
            $value = $value ? 'Yes' : 'No';
        }
        if ($value === null || $value === '') {
            continue;
        }
        $expanded .= '<li><strong>' . escape(statusLabel($field)) . ':</strong> ' . nl2br(escape((string) $value), false) . '</li>';
    }
    if ($expanded !== '') {
        $expanded = '<details class="record-detail"><summary>View details</summary><ul>' . $expanded . '</ul></details>';
    }
    $status = (string) ($data['status'] ?? '');
    if ($record['kind'] === 'family_link_request' && $status !== 'pending_staff') {
        $form = '<p class="muted">No staff action is available in this state.</p>';
    } else {
        $statusOptions = $record['kind'] === 'family_link_request' ? ['approved', 'rejected'] : $definition['statuses'];
        $form = '<form class="inline-form" method="post" action="' . escape($updateAction) . '"><input type="hidden" name="csrf_token" value="' . escape($csrf) . '">'
            . '<input type="hidden" name="id" value="' . escape($record['id']) . '"><label><span class="visually-hidden">Status</span><select name="status">';
    foreach ($statusOptions as $option) {
        $form .= '<option value="' . escape($option) . '"' . ($option === $status ? ' selected' : '') . '>' . escape(statusLabel($option)) . '</option>';
    }
    $form .= '</select></label>';
    if ($record['kind'] === 'inquiry') {
        $form .= '<input name="assignee" maxlength="120" value="' . escape($data['assignee'] ?? '') . '" placeholder="Assigned nominee">'
            . '<input type="date" name="followUpOn" value="' . escape($data['followUpOn'] ?? '') . '"><textarea name="privateNotes" maxlength="2000" placeholder="Private follow-up notes">' . escape($data['privateNotes'] ?? '') . '</textarea>';
    }
    if (in_array($record['kind'], ['registration', 'volunteer_signup', 'pledge'], true)) {
        $form .= '<input type="number" name="crmPersonId" min="1" value="' . escape($data['crmPersonId'] ?? '') . '" placeholder="CRM person ID">';
    }
    if ($record['kind'] === 'volunteer_signup') {
        $form .= '<input type="number" name="hours" min="0" max="1000" step="0.25" value="' . escape($data['hours'] ?? '') . '" placeholder="Seva hours">';
    }
    if ($record['kind'] === 'pledge') {
        $form .= '<input name="receiptReference" maxlength="120" value="' . escape($data['receiptReference'] ?? '') . '" placeholder="Receipt reference">';
    }
    if ($record['kind'] === 'family_link_request') {
        $form .= '<textarea name="staffNotes" maxlength="1000" placeholder="Private review notes">' . escape($data['staffNotes'] ?? '') . '</textarea>';
    }
    $form .= '<button type="submit" class="small">Save</button></form>';
    }
    return '<tr><td><strong>' . escape($title) . '</strong><br><code>' . escape($record['id']) . '</code></td><td>'
        . escape(implode(' · ', $details)) . $expanded . '</td><td><span class="status ' . escape($status) . '">' . escape(statusLabel($status)) . '</span></td><td>' . $form . '</td></tr>';
}

function renderRecordForm(string $kind, string $csrf, string $createAction = '/staff/records'): string
{
    $definition = recordDefinitions()[$kind];
    $html = '<form class="record-form" method="post" action="' . escape($createAction) . '"><input type="hidden" name="csrf_token" value="' . escape($csrf) . '">'
        . '<input type="hidden" name="kind" value="' . escape($kind) . '"><div class="field-grid">';
    foreach ($definition['fields'] as $key => $schema) {
        if ($kind === 'class_update' && $key === 'programTitle') {
            continue;
        }
        $html .= renderField($key, $schema);
    }
    return $html . '</div><button type="submit">Create ' . escape(strtolower((string) $definition['label'])) . '</button></form>';
}

/** @param array<string, mixed> $schema */
function renderField(string $key, array $schema): string
{
    $label = escape($schema['label']);
    $required = $schema['required'] ? ' required' : '';
    $name = escape($key);
    if ($schema['type'] === 'checkbox') {
        return '<label class="check"><input type="checkbox" name="' . $name . '"' . $required . '> ' . $label . '</label>';
    }
    if ($schema['type'] === 'textarea') {
        return '<label class="wide">' . $label . '<textarea name="' . $name . '" maxlength="' . escape($schema['maxLength']) . '"' . $required . '></textarea></label>';
    }
    if ($schema['type'] === 'select') {
        $html = '<label>' . $label . '<select name="' . $name . '"' . $required . '>';
        foreach ($schema['options'] as $option) {
            $html .= '<option value="' . escape($option) . '">' . escape(statusLabel((string) $option)) . '</option>';
        }
        return $html . '</select></label>';
    }
    $type = match ($schema['type']) {
        'datetime' => 'datetime-local',
        'integer', 'number' => 'number',
        default => (string) $schema['type'],
    };
    $attributes = '';
    if ((int) $schema['maxLength'] > 0) {
        $attributes .= ' maxlength="' . escape($schema['maxLength']) . '"';
    }
    if (in_array($schema['type'], ['integer', 'number'], true)) {
        $attributes .= ' min="' . escape($schema['minimum']) . '"';
        if ((float) $schema['maximum'] > 0) {
            $attributes .= ' max="' . escape($schema['maximum']) . '"';
        }
        $attributes .= $schema['type'] === 'number' ? ' step="0.01"' : ' step="1"';
    }
    return '<label>' . $label . '<input type="' . escape($type) . '" name="' . $name . '"' . $attributes . $required . '></label>';
}

/** @param array<int, array<string, mixed>> $records
 *  @param string[] $kinds
 *  @param string[] $statuses
 *  @return array<int, array<string, mixed>>
 */
function publicRecords(array $records, array $kinds, array $statuses): array
{
    return array_values(array_filter($records, static function (array $record) use ($kinds, $statuses): bool {
        $data = is_array($record['data'] ?? null) ? $record['data'] : [];
        if (!in_array($record['kind'] ?? '', $kinds, true) || !in_array($data['status'] ?? '', $statuses, true)) {
            return false;
        }
        if (($record['kind'] ?? '') === 'site_content') {
            $today = gmdate('Y-m-d');
            if (($data['publishStart'] ?? '') !== '' && $data['publishStart'] > $today) {
                return false;
            }
            if (($data['publishEnd'] ?? '') !== '' && $data['publishEnd'] < $today) {
                return false;
            }
        }
        return true;
    }));
}

/** @param array<string, mixed> $record
 *  @param array<int, array<string, mixed>> $allRecords
 */
function relatedRecordSummary(array $record, array $allRecords): string
{
    $kind = (string) ($record['kind'] ?? '');
    $id = (string) ($record['id'] ?? '');
    if (in_array($kind, ['event', 'program'], true)) {
        $related = array_values(array_filter($allRecords, static fn (array $candidate): bool =>
            ($candidate['kind'] ?? '') === 'registration'
            && ($candidate['data']['offeringId'] ?? '') === $id
            && ($candidate['data']['status'] ?? '') !== 'cancelled'));
        $waitlisted = count(array_filter($related, static fn (array $candidate): bool => ($candidate['data']['status'] ?? '') === 'waitlisted'));
        $attended = count(array_filter($related, static fn (array $candidate): bool => in_array($candidate['data']['status'] ?? '', ['checked_in', 'attended'], true)));
        return count($related) . ' registrations · ' . $waitlisted . ' waitlisted · ' . $attended . ' checked in/attended';
    }
    if ($kind === 'volunteer_shift') {
        $related = array_values(array_filter($allRecords, static fn (array $candidate): bool =>
            ($candidate['kind'] ?? '') === 'volunteer_signup'
            && ($candidate['data']['shiftId'] ?? '') === $id
            && ($candidate['data']['status'] ?? '') !== 'cancelled'));
        $hours = array_reduce($related, static fn (float $sum, array $candidate): float => $sum + (float) ($candidate['data']['hours'] ?? 0), 0.0);
        return count($related) . ' seva signups · ' . number_format($hours, 2) . ' hours';
    }
    if ($kind === 'fundraising_campaign') {
        $related = array_values(array_filter($allRecords, static fn (array $candidate): bool =>
            ($candidate['kind'] ?? '') === 'pledge'
            && ($candidate['data']['campaignId'] ?? '') === $id
            && ($candidate['data']['status'] ?? '') !== 'cancelled'));
        $pledged = array_reduce($related, static fn (float $sum, array $candidate): float => $sum + (float) ($candidate['data']['amount'] ?? 0), 0.0);
        $received = array_reduce($related, static fn (float $sum, array $candidate): float =>
            $sum + (in_array($candidate['data']['status'] ?? '', ['received', 'receipted'], true) ? (float) ($candidate['data']['amount'] ?? 0) : 0.0), 0.0);
        return '$' . number_format($pledged, 2) . ' pledged · $' . number_format($received, 2) . ' received';
    }
    return '';
}

/** @param array<int, array<string, mixed>> $campaigns
 *  @param array<int, array<string, mixed>> $pledges
 *  @return array<int, array{name: string, campaign: string}>
 */
function donorWallEntries(array $campaigns, array $pledges): array
{
    $campaignMap = [];
    foreach ($campaigns as $campaign) {
        $campaignMap[(string) $campaign['id']] = $campaign;
    }
    $entries = [];
    foreach ($pledges as $pledge) {
        $data = $pledge['data'];
        $campaign = $campaignMap[(string) ($data['campaignId'] ?? '')] ?? null;
        if (!is_array($campaign) || !($data['donorWallConsent'] ?? false)) {
            continue;
        }
        $threshold = (float) ($campaign['data']['donorWallThreshold'] ?? 0);
        if ((float) ($data['amount'] ?? 0) < $threshold) {
            continue;
        }
        $entries[] = ['name' => (string) $data['name'], 'campaign' => (string) $campaign['data']['title']];
    }
    return $entries;
}

function metric(string $label, int|float|string $value, string $hint): string
{
    return '<article class="metric"><strong>' . escape($value) . '</strong><span>' . escape($label) . '</span><small>' . escape($hint) . '</small></article>';
}

function renderEmpty(string $title, string $message): string
{
    return '<div class="empty"><div aria-hidden="true">✦</div><h3>' . escape($title) . '</h3><p>' . escape($message) . '</p></div>';
}

/** @param array<string, string>|null $errors */
function renderErrors(?array $errors): string
{
    if ($errors === null || $errors === []) {
        return '';
    }
    $html = '<div class="notice error" role="alert"><strong>Please correct the form:</strong><ul>';
    foreach ($errors as $error) {
        $html .= '<li>' . escape($error) . '</li>';
    }
    return $html . '</ul></div>';
}

function formatDateTime(string $value): string
{
    $timestamp = strtotime($value);
    return $timestamp === false ? $value : date('M j, Y · g:i A', $timestamp);
}
