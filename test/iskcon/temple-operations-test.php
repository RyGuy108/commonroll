#!/usr/bin/env php
<?php

declare(strict_types=1);

use Iskcon\TempleOperations\JsonlOperationsStore;
use Iskcon\TempleOperations\OperationsAuthenticationException;
use Iskcon\TempleOperations\OperationsValidationException;

use function Iskcon\TempleOperations\base64UrlEncode;
use function Iskcon\TempleOperations\buildRecord;
use function Iskcon\TempleOperations\canManageKind;
use function Iskcon\TempleOperations\donorWallEntries;
use function Iskcon\TempleOperations\memberSnapshot;
use function Iskcon\TempleOperations\reportSummary;
use function Iskcon\TempleOperations\renderPublicHome;
use function Iskcon\TempleOperations\renderMemberBody;
use function Iskcon\TempleOperations\renderStaffBody;
use function Iskcon\TempleOperations\renderStaffDashboard;
use function Iskcon\TempleOperations\respondToFamilyLinkRequest;
use function Iskcon\TempleOperations\updateRecord;
use function Iskcon\TempleOperations\verifyAccessAssertion;

require dirname(__DIR__, 2) . '/integrations/temple-operations/src/TempleOperations.php';
require dirname(__DIR__, 2) . '/integrations/temple-operations/src/Templates.php';

function templeOperationsAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function templeOperationsRemoveDirectory(string $path): void
{
    if (!is_dir($path)) {
        return;
    }
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $target = $path . '/' . $entry;
        if (is_dir($target) && !is_link($target)) {
            templeOperationsRemoveDirectory($target);
        } else {
            unlink($target);
        }
    }
    rmdir($path);
}

$temporaryDirectory = sys_get_temp_dir() . '/iskcon-temple-operations-' . bin2hex(random_bytes(5));
$store = new JsonlOperationsStore($temporaryDirectory . '/events.jsonl');
$now = new DateTimeImmutable('2026-08-20T12:00:00+00:00');
$ids = [
    '11111111-1111-4111-8111-111111111111',
    '22222222-2222-4222-8222-222222222222',
    '33333333-3333-4333-8333-333333333333',
    '44444444-4444-4444-8444-444444444444',
    '55555555-5555-4555-8555-555555555555',
    '66666666-6666-4666-8666-666666666666',
    '77777777-7777-4777-8777-777777777777',
    '88888888-8888-4888-8888-888888888888',
    '99999999-9999-4999-8999-999999999999',
    'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee',
    'bbbbbbbb-cccc-4ddd-8eee-ffffffffffff',
];

try {
    $event = buildRecord('event', [
        'title' => '  Janmashtami <b>Festival</b>  ',
        'summary' => "Kirtan\nDarshan",
        'startAt' => '2026-09-04T17:00',
        'endAt' => '2026-09-05T00:30',
        'location' => 'ISKCON of Round Rock',
        'recurrence' => '',
        'capacity' => '1200',
        'parkingNotes' => 'Use the approved shuttle lot.',
        'prasadamPlan' => 'Plan for 1,000 servings.',
        'status' => 'published',
    ], '101', 'staff', $now, static fn (): string => $ids[0]);
    templeOperationsAssert($event['data']['title'] === 'Janmashtami Festival', 'Event title sanitization failed.');
    templeOperationsAssert($event['data']['capacity'] === 1200, 'Event capacity was not normalized.');
    $store->save($event, 'created');

    $invalidDateRangeRejected = false;
    try {
        buildRecord('event', [
            'title' => 'Invalid event', 'summary' => 'Invalid range',
            'startAt' => '2026-09-05T10:00', 'endAt' => '2026-09-05T09:00',
            'location' => 'Temple', 'recurrence' => '', 'capacity' => '',
            'parkingNotes' => '', 'prasadamPlan' => '', 'status' => 'draft',
        ], '101');
    } catch (OperationsValidationException $error) {
        $invalidDateRangeRejected = isset($error->errors['endAt']);
    }
    templeOperationsAssert($invalidDateRangeRejected, 'An event ending before it starts was accepted.');

    $missingWaiverRejected = false;
    try {
        buildRecord('registration', [
            'offeringId' => $ids[0], 'offeringTitle' => 'Janmashtami Festival',
            'participantName' => 'Test Child', 'birthDate' => '2016-01-02', 'guardianName' => 'Test Guardian',
            'email' => 'family@example.org', 'phone' => '+1 512 555 0101',
            'emergencyContact' => 'Other Guardian +1 512 555 0102', 'allergies' => '',
            'pickupAuthorized' => 'Test Guardian', 'photoConsent' => false, 'status' => 'submitted',
        ], 'public', 'website');
    } catch (OperationsValidationException $error) {
        $missingWaiverRejected = isset($error->errors['waiverAccepted']);
    }
    templeOperationsAssert($missingWaiverRejected, 'A child/program registration without waiver acknowledgement was accepted.');

    $registration = buildRecord('registration', [
        'offeringId' => $ids[0], 'offeringTitle' => 'Janmashtami Festival',
        'participantName' => 'Test Child', 'birthDate' => '2016-01-02', 'guardianName' => 'Test Guardian',
        'email' => 'FAMILY@example.org', 'phone' => '+1 512 555 0101',
        'emergencyContact' => 'Other Guardian +1 512 555 0102', 'allergies' => 'Peanuts',
        'pickupAuthorized' => 'Test Guardian', 'waiverAccepted' => true, 'photoConsent' => false,
        'status' => 'submitted',
    ], 'public', 'website', $now, static fn (): string => $ids[1]);
    $store->save($registration, 'created');
    $linkedRegistration = updateRecord($registration, ['status' => 'enrolled', 'crmPersonId' => '77'], '108', $now->modify('+5 minutes'));
    $store->save($linkedRegistration, 'updated');
    templeOperationsAssert($linkedRegistration['revision'] === 2, 'Record revision was not incremented.');
    templeOperationsAssert($linkedRegistration['data']['crmPersonId'] === 77, 'CRM person linking was not normalized.');
    templeOperationsAssert(count($store->all('registration')) === 1, 'Projection returned duplicate revisions.');

    templeOperationsAssert(canManageKind(['programs'], 'registration'), 'Program nominees cannot manage registrations.');
    templeOperationsAssert(!canManageKind(['programs'], 'pledge'), 'Program nominees received finance access.');
    templeOperationsAssert(canManageKind(['admin'], 'pledge'), 'Operations administrators do not receive all operations roles.');

    $campaign = buildRecord('fundraising_campaign', [
        'title' => 'Temple Renovation Seva', 'summary' => 'Renovation support', 'goal' => 100000,
        'currency' => 'USD', 'allowedMethods' => 'PayPal, Zelle, Venmo, check, and corporate match',
        'donorWallThreshold' => 5000, 'status' => 'published',
    ], '114', 'staff', $now, static fn (): string => $ids[2]);
    $pledge = buildRecord('pledge', [
        'campaignId' => $ids[2], 'campaignTitle' => 'Temple Renovation Seva', 'name' => 'Test Donor',
        'email' => 'donor@example.org', 'amount' => 6000, 'currency' => 'USD', 'paymentMethod' => 'Check',
        'corporateMatch' => false, 'donorWallConsent' => true, 'receiptReference' => 'TEST-1',
        'crmPersonId' => 77, 'status' => 'received',
    ], '114', 'staff', $now, static fn (): string => $ids[3]);
    $summary = reportSummary([$event, $linkedRegistration, $campaign, $pledge]);
    templeOperationsAssert($summary['publishedOfferings'] === 1, 'Published offering report is incorrect.');
    templeOperationsAssert($summary['receivedContributions'] === 6000.0, 'Contribution report is incorrect.');
    templeOperationsAssert(count(donorWallEntries([$campaign], [$pledge])) === 1, 'Approved donor-wall entry was not published.');
    $pledge['data']['donorWallConsent'] = false;
    templeOperationsAssert(donorWallEntries([$campaign], [$pledge]) === [], 'Donor-wall opt-out was ignored.');

    $gopalVidya = buildRecord('program', [
        'title' => 'Gopal Vidya', 'summary' => 'Fictional learning track for tests.',
        'learningTrack' => 'gopal-vidya', 'ageRange' => 'Placement required', 'term' => 'Fall',
        'schedule' => 'Sundays', 'location' => 'ISKCON of Round Rock', 'instructor' => 'Test Teacher',
        'resourceUrl' => 'https://example.org/gopal', 'capacity' => 25, 'waitlistEnabled' => true,
        'status' => 'published',
    ], '108', 'staff', $now, static fn (): string => $ids[4]);
    $classRegistration = buildRecord('registration', [
        'offeringId' => $ids[4], 'offeringTitle' => 'Gopal Vidya', 'participantName' => 'Test Member',
        'birthDate' => '', 'guardianName' => '', 'email' => 'member@example.org', 'phone' => '+1 512 555 0199',
        'emergencyContact' => 'Test Contact +1 512 555 0198', 'allergies' => '', 'pickupAuthorized' => '',
        'waiverAccepted' => true, 'photoConsent' => false, 'crmPersonId' => 77, 'status' => 'enrolled',
    ], '108', 'staff', $now, static fn (): string => $ids[5]);
    $classUpdate = buildRecord('class_update', [
        'programId' => $ids[4], 'programTitle' => 'Gopal Vidya', 'title' => 'Bring your workbook',
        'summary' => 'This is a fictional member-only class update.', 'updateType' => 'assignment',
        'dueOn' => '2026-08-30', 'resourceUrl' => 'https://example.org/gopal/workbook', 'status' => 'published',
    ], '108', 'staff', $now, static fn (): string => $ids[6]);
    $familyRequest = buildRecord('family_link_request', [
        'requesterCrmPersonId' => 77, 'requesterName' => 'Requesting Member',
        'requesterEmail' => 'member@example.org', 'inviteeEmail' => 'relative@example.org',
        'inviteeCrmPersonId' => '', 'inviteeName' => '', 'relationship' => 'sibling',
        'note' => 'Fictional test request', 'adultAccountConfirmed' => true,
        'respondedAt' => '', 'staffNotes' => '', 'status' => 'pending_member',
    ], '77', 'member', $now, static fn (): string => $ids[7]);
    $store->save($familyRequest, 'created');
    $duplicateFamilyRequest = $familyRequest;
    $duplicateFamilyRequest['id'] = '99999999-9999-4999-8999-999999999999';
    try {
        $store->save($duplicateFamilyRequest, 'created');
        throw new RuntimeException('The store accepted a duplicate active household pair.');
    } catch (OperationsValidationException $error) {
        templeOperationsAssert(isset($error->errors['duplicate']), 'The duplicate household pair failed for an unexpected reason.');
    }
    try {
        updateRecord($familyRequest, ['status' => 'approved'], '112', $now);
        throw new RuntimeException('Staff approved a household request before invited-member consent.');
    } catch (OperationsValidationException) {
    }
    $acceptedFamily = respondToFamilyLinkRequest(
        $familyRequest,
        ['sub' => '88', 'name' => 'Invited Relative', 'email' => 'relative@example.org'],
        'accept',
        $now->modify('+10 minutes')
    );
    templeOperationsAssert($acceptedFamily['data']['status'] === 'pending_staff', 'Member acceptance did not require staff review.');
    $approvedFamily = updateRecord(
        $acceptedFamily,
        ['status' => 'approved', 'staffNotes' => 'Fictional identities reviewed.'],
        '112',
        $now->modify('+15 minutes')
    );
    templeOperationsAssert($approvedFamily['data']['status'] === 'approved', 'Staff could not approve a mutually accepted household link.');
    $memberHtml = renderMemberBody(
        [$gopalVidya, $classRegistration, $classUpdate, $approvedFamily],
        ['sub' => '77', 'name' => 'Requesting Member', 'email' => 'member@example.org', 'roles' => ['member']],
        '/',
        str_repeat('e', 64)
    );
    templeOperationsAssert(str_contains($memberHtml, 'My household group'), 'The member household group did not render.');
    templeOperationsAssert(str_contains($memberHtml, 'Invited Relative'), 'The approved family connection did not render for the member.');
    templeOperationsAssert(str_contains($memberHtml, 'Bring your workbook'), 'A linked class update did not render for the enrolled member.');
    $otherMemberHtml = renderMemberBody(
        [$gopalVidya, $classRegistration, $classUpdate],
        ['sub' => '99', 'name' => 'Other Member', 'email' => 'other@example.org', 'roles' => ['member']],
        '/',
        str_repeat('f', 64)
    );
    templeOperationsAssert(!str_contains($otherMemberHtml, 'Bring your workbook'), 'A member-only class update leaked to an unrelated member.');

    $memberPreference = buildRecord('member_preference', [
        'crmPersonId' => 77, 'classReminders' => true, 'eventReminders' => false,
        'sevaReminders' => true, 'householdUpdates' => false, 'status' => 'active',
    ], '77', 'member-mobile', $now, static fn (): string => $ids[8]);
    $memberServiceRequest = buildRecord('member_service_request', [
        'crmPersonId' => 77, 'memberName' => 'Requesting Member', 'memberEmail' => 'member@example.org',
        'requestType' => 'privacy_question', 'details' => 'Please explain the retention policy.',
        'privateNotes' => 'Private staff response draft.', 'status' => 'in_review',
    ], '77', 'member-mobile', $now, static fn (): string => $ids[9]);
    $otherServiceRequest = buildRecord('member_service_request', [
        'crmPersonId' => 99, 'memberName' => 'Other Member', 'memberEmail' => 'other@example.org',
        'requestType' => 'profile_correction', 'details' => 'Other member secret details.',
        'privateNotes' => 'Other staff-only notes.', 'status' => 'submitted',
    ], '99', 'member-mobile', $now, static fn (): string => $ids[10]);
    $snapshot = memberSnapshot([
        $gopalVidya, $classRegistration, $classUpdate, $approvedFamily, $pledge,
        $memberPreference, $memberServiceRequest, $otherServiceRequest,
    ], ['sub' => '77', 'name' => 'Requesting Member', 'email' => 'member@example.org']);
    templeOperationsAssert($snapshot['schemaVersion'] === 1, 'The mobile member snapshot schema changed unexpectedly.');
    templeOperationsAssert(count($snapshot['classUpdates']) === 1, 'Enrollment-scoped class updates were not projected.');
    templeOperationsAssert(count($snapshot['activity']) === 2, 'Linked registration and contribution activity were not projected.');
    templeOperationsAssert($snapshot['preferences']['eventReminders'] === false, 'Member reminder preferences were not projected.');
    templeOperationsAssert(count($snapshot['serviceRequests']) === 1, 'Another member service request leaked into the snapshot.');
    $snapshotJson = json_encode($snapshot, JSON_THROW_ON_ERROR);
    templeOperationsAssert(!str_contains($snapshotJson, 'Private staff response draft'), 'Private staff notes leaked into the member API.');
    templeOperationsAssert(!str_contains($snapshotJson, 'Other member secret details'), 'Another member details leaked into the member API.');
    $inviteeSnapshot = memberSnapshot(
        [$approvedFamily],
        ['sub' => '88', 'name' => 'Invited Relative', 'email' => 'new-email@example.org']
    );
    templeOperationsAssert(
        count($inviteeSnapshot['household']['approved']) === 1,
        'An approved household link was not anchored to the invited CRM person ID.'
    );
    $reusedEmailSnapshot = memberSnapshot(
        [$approvedFamily],
        ['sub' => '99', 'name' => 'Unrelated Member', 'email' => 'relative@example.org']
    );
    templeOperationsAssert(
        $reusedEmailSnapshot['household']['approved'] === [],
        'A reused email address exposed an approved household link for another CRM person.'
    );

    $staffHtml = renderStaffDashboard(
        [$event, $linkedRegistration, $campaign, $pledge],
        ['sub' => '101', 'name' => 'Test Admin', 'roles' => ['member', 'admin', 'programs', 'volunteers', 'care', 'finance', 'publisher']],
        str_repeat('a', 64)
    );
    templeOperationsAssert(str_contains($staffHtml, 'Temple Operations'), 'Staff dashboard did not render.');
    templeOperationsAssert(str_contains($staffHtml, 'Registrations and attendance'), 'Staff registration queue did not render.');
    templeOperationsAssert(str_contains($staffHtml, 'Temple Renovation Seva'), 'Finance record did not render for an administrator.');
    $nativeStaffHtml = renderStaffBody(
        [$event, $linkedRegistration, $campaign, $pledge],
        ['sub' => '101', 'name' => 'Test Admin', 'roles' => ['member', 'admin', 'programs', 'volunteers', 'care', 'finance', 'publisher']],
        str_repeat('c', 64),
        null,
        null,
        [
            'member' => '/plugins/iskcon-temple-operations/member',
            'public' => 'https://operations.example.org/',
            'create' => '/plugins/iskcon-temple-operations/staff/records',
            'update' => '/plugins/iskcon-temple-operations/staff/records/update',
            'templates' => '/plugins/iskcon-temple-operations/staff/templates',
            'finance' => ['Finance dashboard' => '/finance/'],
        ]
    );
    templeOperationsAssert(str_contains($nativeStaffHtml, 'iskcon-ops-workspace'), 'Native CRM workspace wrapper did not render.');
    templeOperationsAssert(str_contains($nativeStaffHtml, 'action="/plugins/iskcon-temple-operations/staff/records"'), 'Native create route was not applied.');
    templeOperationsAssert(str_contains($nativeStaffHtml, 'action="/plugins/iskcon-temple-operations/staff/records/update"'), 'Native update route was not applied.');
    templeOperationsAssert(str_contains($nativeStaffHtml, 'One contribution workflow'), 'ChurchCRM finance bridge did not render.');
    $publicHtml = renderPublicHome([$event, $campaign], str_repeat('b', 64));
    templeOperationsAssert(str_contains($publicHtml, 'Janmashtami Festival'), 'Published event did not render publicly.');
    templeOperationsAssert(!str_contains($publicHtml, 'Test Child'), 'Private registration data leaked into the public page.');
    $embeddedPublicHtml = renderPublicHome([$event, $campaign], str_repeat('d', 64), null, true);
    templeOperationsAssert(str_contains($embeddedPublicHtml, '<body class="is-embedded">'), 'Wix embed presentation did not render.');
    templeOperationsAssert(str_contains($embeddedPublicHtml, 'embed=wix'), 'Wix embed navigation was not preserved.');

    $key = hash('sha256', 'operations-test-key');
    $issuedAt = 1787227200;
    $claims = [
        'v' => 1, 'iss' => 'iskcon-round-rock-crm', 'aud' => 'iskcon-temple-operations',
        'sub' => '101', 'name' => 'Test Admin', 'email' => 'ADMIN@example.org',
        'roles' => ['member', 'admin'], 'iat' => $issuedAt, 'exp' => $issuedAt + 60,
        'jti' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
    ];
    $payload = base64UrlEncode(json_encode($claims, JSON_THROW_ON_ERROR));
    $assertion = $payload . '.' . base64UrlEncode(hash_hmac('sha256', $payload, $key, true));
    $verified = verifyAccessAssertion($assertion, $key, $issuedAt + 10);
    templeOperationsAssert($verified['email'] === 'admin@example.org', 'Access assertion email normalization failed.');
    templeOperationsAssert(in_array('admin', $verified['roles'], true), 'Access assertion roles were lost.');

    $expiredRejected = false;
    try {
        verifyAccessAssertion($assertion, $key, $issuedAt + 120);
    } catch (OperationsAuthenticationException) {
        $expiredRejected = true;
    }
    templeOperationsAssert($expiredRejected, 'An expired Temple Operations assertion was accepted.');

    echo "ISKCON Temple Operations tests passed.\n";
} finally {
    templeOperationsRemoveDirectory($temporaryDirectory);
}
