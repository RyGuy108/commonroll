#!/usr/bin/env php
<?php

declare(strict_types=1);

use Iskcon\PublicIntake\FileRateLimiter;
use Iskcon\PublicIntake\JsonlSubmissionStore;
use Iskcon\PublicIntake\ValidationException;

use function Iskcon\PublicIntake\buildSubmission;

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

    $exportRows = iskconExportPublicIntakeRows($store->all());
    intakeAssert(count($exportRows) === 2, 'Pending submissions were not exported.');
    intakeAssert($exportRows[0]['Email Consent'] === 'Confirmed', 'Export lost email consent.');
    intakeAssert(
        str_contains($exportRows[1]['Review Flags'], 'possible_duplicate'),
        'Export lost the possible-duplicate review flag.'
    );

    iskconWriteContactCsv($exportPath, ISKCON_PUBLIC_INTAKE_EXPORT_HEADERS, $exportRows);
    $staged = iskconStageContacts([['source' => 'website', 'path' => $exportPath]]);
    intakeAssert($staged['summary']['inputRows'] === 2, 'Website export row count was not retained.');
    intakeAssert($staged['summary']['uniqueContacts'] === 1, 'Website duplicates were not merged.');
    intakeAssert($staged['summary']['duplicatesMerged'] === 1, 'Website duplicate count is incorrect.');
    intakeAssert(
        $staged['staged'][0]['Contact Source (Person Custom)'] === 'Website',
        'ChurchCRM staging did not preserve the website source.'
    );
} finally {
    foreach ([$queuePath, $rateLimitPath, $exportPath] as $temporaryFile) {
        if (is_file($temporaryFile)) {
            unlink($temporaryFile);
        }
    }
    if (is_dir($temporaryDirectory)) {
        rmdir($temporaryDirectory);
    }
}

echo "ISKCON public intake tests passed.\n";
