#!/usr/bin/env php
<?php

declare(strict_types=1);

use Iskcon\PublicIntake\FileRateLimiter;
use Iskcon\PublicIntake\ContactImportException;
use Iskcon\PublicIntake\JsonlContactImportReceiptStore;
use Iskcon\PublicIntake\JsonlReviewDecisionStore;
use Iskcon\PublicIntake\JsonlSubmissionStore;
use Iskcon\PublicIntake\JsonNonceStore;
use Iskcon\PublicIntake\ReviewAuthenticationException;
use Iskcon\PublicIntake\ValidationException;

use function Iskcon\PublicIntake\approvedIntakeExportRows;
use function Iskcon\PublicIntake\base64UrlEncode;
use function Iskcon\PublicIntake\buildSubmission;
use function Iskcon\PublicIntake\createContactImportAssertion;
use function Iskcon\PublicIntake\reviewCounts;
use function Iskcon\PublicIntake\verifyContactImportReceiptAssertion;
use function Iskcon\PublicIntake\verifyReviewAssertion;

require dirname(__DIR__, 2) . '/integrations/public-intake/src/Intake.php';
require dirname(__DIR__, 2) . '/scripts/iskcon-public-intake-export.php';

function intakeAssert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, $message . "\n");
        exit(1);
    }
}

$hashKey = 'test-only-intake-hash-key-that-is-not-secret';
$submittedAt = new DateTimeImmutable('2026-08-18T20:00:00+00:00');
$validInput = [
    'firstName' => '  Anjali ',
    'lastName' => ' Rao ',
    'email' => 'ANJALI.RAO@EXAMPLE.COM',
    'mobilePhone' => '(512) 555-0199',
    'emailConsent' => 'on',
    'whatsAppConsent' => true,
    'privacyAcknowledged' => '1',
    'interests' => ['events', 'volunteering', 'not-a-real-interest'],
    'notes' => '<b>Interested</b> in Sunday seva.',
    'sourcePage' => 'https://www.roundrockiskcon.com/contact',
];

$submission = buildSubmission(
    $validInput,
    $hashKey,
    $submittedAt,
    static fn (): string => '11111111-1111-4111-8111-111111111111'
);

intakeAssert($submission['contact']['firstName'] === 'Anjali', 'First name was not normalized.');
intakeAssert($submission['contact']['email'] === 'anjali.rao@example.com', 'Email was not normalized.');
intakeAssert($submission['contact']['mobilePhone'] === '+15125550199', 'Phone was not normalized.');
intakeAssert($submission['consent']['email'] === 'confirmed', 'Email consent was not captured.');
intakeAssert($submission['consent']['whatsApp'] === 'confirmed', 'WhatsApp consent was not captured.');
intakeAssert(
    $submission['interests'] === ['events', 'volunteering'],
    'Unknown or duplicate interests were not filtered.'
);
intakeAssert($submission['notes'] === 'Interested in Sunday seva.', 'Notes were not cleaned.');
intakeAssert($submission['status'] === 'pending_review', 'Website intake must remain pending review.');

try {
    buildSubmission([
        'firstName' => 'Anjali',
        'lastName' => 'Rao',
        'email' => 'not-an-email',
        'privacyAcknowledged' => false,
    ], $hashKey);
    intakeAssert(false, 'Invalid intake unexpectedly passed validation.');
} catch (ValidationException $error) {
    intakeAssert(isset($error->errors()['email']), 'Invalid email error was not returned.');
    intakeAssert(
        isset($error->errors()['privacyAcknowledged']),
        'Missing privacy acknowledgement error was not returned.'
    );
}

$temporaryDirectory = sys_get_temp_dir() . '/iskcon-public-intake-' . bin2hex(random_bytes(6));
$queuePath = $temporaryDirectory . '/submissions.jsonl';
$rateLimitPath = $temporaryDirectory . '/rate-limits.json';
$decisionPath = $temporaryDirectory . '/review-decisions.jsonl';
$noncePath = $temporaryDirectory . '/review-nonces.json';
$receiptPath = $temporaryDirectory . '/import-receipts.jsonl';
$exportPath = $temporaryDirectory . '/website-signups.csv';

try {
    $store = new JsonlSubmissionStore($queuePath);
    $firstStored = $store->append($submission);
    $secondSubmission = $submission;
    $secondSubmission['id'] = '22222222-2222-4222-8222-222222222222';
    $secondStored = $store->append($secondSubmission);

    intakeAssert($firstStored['reviewFlags'] === [], 'The first submission was incorrectly flagged.');
    intakeAssert(
        in_array('possible_duplicate', $secondStored['reviewFlags'], true),
        'A repeated contact was not flagged for review.'
    );
    intakeAssert(
        $secondStored['possibleDuplicateOf'] === $firstStored['id'],
        'The possible duplicate did not reference the earlier submission.'
    );
    intakeAssert(count($store->all()) === 2, 'The private queue did not retain both submissions.');

    $limiter = new FileRateLimiter($rateLimitPath, $hashKey);
    intakeAssert($limiter->allow('192.0.2.1', 2, 3600, 1000), 'First rate-limit attempt failed.');
    intakeAssert($limiter->allow('192.0.2.1', 2, 3600, 1001), 'Second rate-limit attempt failed.');
    intakeAssert(!$limiter->allow('192.0.2.1', 2, 3600, 1002), 'Rate limit was not enforced.');
    $rateLimitState = (string) file_get_contents($rateLimitPath);
    intakeAssert(!str_contains($rateLimitState, '192.0.2.1'), 'The rate limiter stored a raw client address.');
    intakeAssert($limiter->allow('198.51.100.1', 2, 3600, 5000), 'A later rate-limit identity failed.');
    $prunedRateLimitState = json_decode((string) file_get_contents($rateLimitPath), true, 512, JSON_THROW_ON_ERROR);
    intakeAssert(count($prunedRateLimitState) === 1, 'Expired rate-limit identifiers were not pruned.');

    $reviewKey = 'test-review-sso-key-that-is-long-enough-for-use';
    $assertionClaims = [
        'v' => 1,
        'iss' => 'iskcon-round-rock-crm',
        'aud' => 'iskcon-public-intake-review',
        'sub' => '1',
        'iat' => 2000,
        'exp' => 2060,
        'jti' => '0123456789abcdef0123456789abcdef',
    ];
    $encodedClaims = base64UrlEncode(json_encode($assertionClaims, JSON_THROW_ON_ERROR));
    $assertion = $encodedClaims . '.'
        . base64UrlEncode(hash_hmac('sha256', $encodedClaims, $reviewKey, true));
    $verifiedClaims = verifyReviewAssertion($assertion, $reviewKey, 2020);
    intakeAssert($verifiedClaims['sub'] === '1', 'The review assertion lost its nominated user ID.');
    try {
        verifyReviewAssertion($assertion . 'tampered', $reviewKey, 2020);
        intakeAssert(false, 'A tampered review assertion was accepted.');
    } catch (ReviewAuthenticationException) {
    }

    $nonceStore = new JsonNonceStore($noncePath);
    intakeAssert($nonceStore->consume($verifiedClaims['jti'], $verifiedClaims['exp'], 2020), 'A fresh review assertion nonce was rejected.');
    intakeAssert(!$nonceStore->consume($verifiedClaims['jti'], $verifiedClaims['exp'], 2021), 'A replayed review assertion nonce was accepted.');

    $decisionStore = new JsonlReviewDecisionStore($decisionPath);
    $decisionStore->append(
        $firstStored['id'],
        'approved',
        'Ready for staging.',
        1,
        new DateTimeImmutable('2026-08-18T21:00:00+00:00'),
        static fn (): string => '33333333-3333-4333-8333-333333333333'
    );
    $decisionStore->append(
        $secondStored['id'],
        'approved',
        '',
        1,
        new DateTimeImmutable('2026-08-18T21:01:00+00:00'),
        static fn (): string => '44444444-4444-4444-8444-444444444444'
    );
    $decisionStore->append(
        $secondStored['id'],
        'hold',
        '<b>Possible duplicate</b>',
        1,
        new DateTimeImmutable('2026-08-18T21:02:00+00:00'),
        static fn (): string => '55555555-5555-4555-8555-555555555555'
    );
    $latestDecisions = $decisionStore->latestBySubmissionId();
    intakeAssert($latestDecisions[$secondStored['id']]['decision'] === 'hold', 'The latest review decision was not used.');
    intakeAssert($latestDecisions[$secondStored['id']]['note'] === 'Possible duplicate', 'Review notes were not cleaned.');
    $counts = reviewCounts($store->all(), $latestDecisions);
    intakeAssert(
        $counts === ['pending' => 0, 'approved' => 1, 'hold' => 1, 'imported' => 0, 'total' => 2],
        'Review status counts are incorrect.'
    );

    $importAssertion = createContactImportAssertion(
        $firstStored,
        $latestDecisions[$firstStored['id']],
        1,
        $reviewKey,
        2100,
        static fn (): string => 'abcdefabcdefabcdefabcdefabcdefab'
    );
    intakeAssert(substr_count($importAssertion, '.') === 1, 'The approved contact import handoff was not signed.');
    intakeAssert(!str_contains($importAssertion, 'anjali.rao@example.com'), 'Contact data appeared unencoded in the import handoff.');

    $exportRows = approvedIntakeExportRows($store->all(), $latestDecisions);
    intakeAssert(count($exportRows) === 1, 'The export did not restrict output to approved submissions.');
    intakeAssert($exportRows[0]['Email Consent'] === 'Confirmed', 'Export lost email consent.');
    intakeAssert($exportRows[0]['Submission ID'] === $firstStored['id'], 'The held duplicate was incorrectly exported.');

    iskconWriteContactCsv($exportPath, ISKCON_PUBLIC_INTAKE_EXPORT_HEADERS, $exportRows);
    $staged = iskconStageContacts([['source' => 'website', 'path' => $exportPath]]);
    intakeAssert($staged['summary']['inputRows'] === 1, 'Website export row count was not retained.');
    intakeAssert($staged['summary']['uniqueContacts'] === 1, 'Website duplicates were not merged.');
    intakeAssert($staged['summary']['duplicatesMerged'] === 0, 'The held duplicate reached contact staging.');
    intakeAssert(
        $staged['staged'][0]['Contact Source (Person Custom)'] === 'Website',
        'ChurchCRM staging did not preserve the website source.'
    );

    $receiptClaims = [
        'v' => 1,
        'iss' => 'iskcon-round-rock-crm',
        'aud' => 'iskcon-public-intake-import-receipt',
        'sub' => '1',
        'iat' => 2200,
        'exp' => 2260,
        'jti' => 'fedcbafedcbafedcbafedcbafedcbafe',
        'submissionId' => $firstStored['id'],
        'personId' => 42,
        'outcome' => 'created',
    ];
    $encodedReceipt = base64UrlEncode(json_encode($receiptClaims, JSON_THROW_ON_ERROR));
    $receiptAssertion = $encodedReceipt . '.'
        . base64UrlEncode(hash_hmac('sha256', $encodedReceipt, $reviewKey, true));
    $verifiedReceipt = verifyContactImportReceiptAssertion($receiptAssertion, $reviewKey, 2220);
    intakeAssert($verifiedReceipt['personId'] === 42, 'The import receipt lost the ChurchCRM person ID.');

    $receiptStore = new JsonlContactImportReceiptStore($receiptPath);
    $receiptStore->append(
        $verifiedReceipt,
        new DateTimeImmutable('2026-08-18T22:00:00+00:00'),
        static fn (): string => '66666666-6666-4666-8666-666666666666'
    );
    $latestImports = $receiptStore->latestBySubmissionId();
    intakeAssert(
        $latestImports[$firstStored['id']]['personId'] === 42,
        'The latest ChurchCRM import receipt was not indexed by submission.'
    );
    $postImportCounts = reviewCounts($store->all(), $latestDecisions, $latestImports);
    intakeAssert(
        $postImportCounts === ['pending' => 0, 'approved' => 0, 'hold' => 1, 'imported' => 1, 'total' => 2],
        'Imported contacts were not separated from ready-to-import approvals.'
    );
    intakeAssert(
        approvedIntakeExportRows($store->all(), $latestDecisions, $latestImports) === [],
        'An already-imported contact remained in the approved CSV export.'
    );
    try {
        $receiptStore->append($verifiedReceipt);
        intakeAssert(false, 'A duplicate import receipt was accepted.');
    } catch (ContactImportException) {
    }
} finally {
    foreach ([$queuePath, $rateLimitPath, $decisionPath, $noncePath, $receiptPath, $exportPath] as $temporaryFile) {
        if (is_file($temporaryFile)) {
            unlink($temporaryFile);
        }
    }
    if (is_dir($temporaryDirectory)) {
        rmdir($temporaryDirectory);
    }
}

echo "ISKCON public intake tests passed.\n";
