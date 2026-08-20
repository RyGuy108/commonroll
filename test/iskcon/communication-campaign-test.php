#!/usr/bin/env php
<?php

declare(strict_types=1);

use ChurchCRM\Plugins\IskconCommunications\CampaignApproval;
use Iskcon\CommunicationApproval\CampaignAuthenticationException;
use Iskcon\CommunicationApproval\CampaignValidationException;
use Iskcon\CommunicationApproval\JsonlCampaignStore;
use Iskcon\CommunicationApproval\JsonNonceStore;

use function Iskcon\CommunicationApproval\createApprovedExportClaims;
use function Iskcon\CommunicationApproval\signCampaignClaims;
use function Iskcon\CommunicationApproval\verifyCampaignClaims;

require dirname(__DIR__, 2) . '/integrations/communication-approval/src/Campaigns.php';
require dirname(__DIR__, 2) . '/integrations/churchcrm-plugins/iskcon-communications/src/CampaignApproval.php';

function campaignAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function campaignExpectException(callable $operation, string $expectedClass, string $message): void
{
    try {
        $operation();
    } catch (Throwable $error) {
        if ($error instanceof $expectedClass) {
            return;
        }
        throw new RuntimeException($message . ' Wrong exception: ' . $error::class, 0, $error);
    }
    throw new RuntimeException($message);
}

$key = 'campaign-unit-test-key-at-least-thirty-two-characters';
$now = 1_800_000_000;
$claims = [
    'v' => 1,
    'iss' => 'iskcon-round-rock-crm',
    'aud' => 'iskcon-communication-campaigns',
    'scope' => 'campaign-draft',
    'sub' => '11',
    'roles' => ['coordinator'],
    'iat' => $now,
    'exp' => $now + 60,
    'jti' => str_repeat('a', 32),
    'campaignId' => '12345678-1234-4123-8123-123456789abc',
    'channel' => 'email',
    'interest' => 'events',
    'title' => 'Fictional festival reminder',
    'message' => "Hare Krishna,\n\nThis is a fictional test message.",
    'recipientCount' => 2,
    'audienceFingerprint' => str_repeat('b', 64),
];
$assertion = signCampaignClaims($claims, $key);
$verified = verifyCampaignClaims(
    $assertion,
    $key,
    'iskcon-round-rock-crm',
    'iskcon-communication-campaigns',
    'campaign-draft',
    90,
    $now
);
campaignAssert($verified['sub'] === '11', 'A valid signed draft was not verified.');
campaignExpectException(
    static fn () => verifyCampaignClaims(
        $assertion . 'tampered',
        $key,
        'iskcon-round-rock-crm',
        'iskcon-communication-campaigns',
        'campaign-draft',
        90,
        $now
    ),
    CampaignAuthenticationException::class,
    'A tampered campaign assertion was accepted.'
);

$recipients = [
    ['contact' => 'b@example.invalid', 'personIds' => [4, 2]],
    ['contact' => 'a@example.invalid', 'personIds' => [1]],
];
$reordered = [
    ['contact' => 'a@example.invalid', 'personIds' => [1]],
    ['contact' => 'b@example.invalid', 'personIds' => [2, 4]],
];
campaignAssert(
    CampaignApproval::audienceFingerprint($recipients) === CampaignApproval::audienceFingerprint($reordered),
    'The audience fingerprint changed when only recipient order changed.'
);
$changed = $reordered;
$changed[1]['personIds'][] = 9;
campaignAssert(
    CampaignApproval::audienceFingerprint($recipients) !== CampaignApproval::audienceFingerprint($changed),
    'The audience fingerprint did not change with the represented people.'
);

$temporaryDirectory = sys_get_temp_dir() . '/iskcon-campaign-unit-' . bin2hex(random_bytes(6));
$eventPath = $temporaryDirectory . '/events.jsonl';
$noncePath = $temporaryDirectory . '/nonces.json';
$store = new JsonlCampaignStore($eventPath);
$nonceStore = new JsonNonceStore($noncePath);
$instant = new DateTimeImmutable('@' . $now);

try {
    campaignAssert($nonceStore->consume(str_repeat('c', 32), $now + 60, $now), 'A new handoff nonce was rejected.');
    campaignAssert(!$nonceStore->consume(str_repeat('c', 32), $now + 60, $now), 'A replayed handoff nonce was accepted.');

    $created = $store->createDraft($claims, $instant);
    campaignAssert($created['type'] === 'draft.created', 'The draft-created audit event was not appended.');
    campaignAssert($store->find($claims['campaignId'])['status'] === 'draft', 'The new campaign is not a draft.');
    campaignExpectException(
        static fn () => $store->createDraft($claims, $instant),
        CampaignValidationException::class,
        'The same campaign draft was imported twice.'
    );
    campaignExpectException(
        static fn () => $store->submit($claims['campaignId'], 12, $instant),
        CampaignValidationException::class,
        'A different coordinator submitted the draft.'
    );
    $store->submit($claims['campaignId'], 11, $instant->modify('+1 minute'));
    campaignExpectException(
        static fn () => $store->decide($claims['campaignId'], 'approved', '', 11, $instant),
        CampaignValidationException::class,
        'The campaign creator approved their own campaign.'
    );
    $store->decide(
        $claims['campaignId'],
        'approved',
        'Approved for the fictional test only.',
        21,
        $instant->modify('+2 minutes')
    );
    $approved = $store->find($claims['campaignId']);
    campaignAssert(
        $approved['status'] === 'approved' && $approved['approverId'] === 21,
        'The separate approval was not replayed into campaign state.'
    );
    campaignExpectException(
        static fn () => $store->decide($claims['campaignId'], 'rejected', '', 22, $instant),
        CampaignValidationException::class,
        'A final campaign decision was overwritten.'
    );

    $export = createApprovedExportClaims($approved, 11, $key, $now);
    $exportClaims = verifyCampaignClaims(
        $export,
        $key,
        'iskcon-communication-campaigns',
        'iskcon-round-rock-crm-campaign-export',
        'approved-export',
        180,
        $now
    );
    campaignAssert(
        $exportClaims['approverId'] === 21 && $exportClaims['campaignId'] === $claims['campaignId'],
        'The approved export handoff lost its approver or campaign binding.'
    );
    campaignExpectException(
        static fn () => createApprovedExportClaims($approved, 12, $key, $now),
        CampaignValidationException::class,
        'A coordinator other than the creator received an approved export.'
    );

    $events = file($eventPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    campaignAssert(is_array($events) && count($events) === 3, 'The append-only campaign audit event count is wrong.');
    campaignAssert(!str_contains(implode("\n", $events), '@example.invalid'), 'Recipient contact data entered the campaign audit log.');
    echo "ISKCON communication campaign tests passed.\n";
} finally {
    foreach ([$eventPath, $noncePath] as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
    if (is_dir($temporaryDirectory)) {
        rmdir($temporaryDirectory);
    }
}
