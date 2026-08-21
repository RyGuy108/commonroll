#!/usr/bin/env php
<?php

declare(strict_types=1);

use Iskcon\PublicIntake\ContactMigrationException;
use Iskcon\PublicIntake\JsonlContactMigrationBatchStore;
use Iskcon\PublicIntake\JsonlReviewDecisionStore;
use Iskcon\PublicIntake\JsonlSubmissionStore;

use function Iskcon\PublicIntake\base64UrlDecode;
use function Iskcon\PublicIntake\buildContactMigrationPlan;
use function Iskcon\PublicIntake\commitContactMigrationPlan;
use function Iskcon\PublicIntake\createContactImportAssertion;

require dirname(__DIR__, 2) . '/scripts/iskcon-contact-stage.php';
require dirname(__DIR__, 2) . '/integrations/public-intake/src/Intake.php';
require dirname(__DIR__, 2) . '/integrations/public-intake/src/ContactMigration.php';
require dirname(__DIR__, 2) . '/integrations/public-intake/src/Review.php';
require dirname(__DIR__, 2) . '/scripts/iskcon-contact-migration.php';

function contactMigrationAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function contactMigrationRemoveDirectory(string $path): void
{
    if (!is_dir($path)) {
        return;
    }
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $target = $path . '/' . $entry;
        if (is_dir($target)) {
            contactMigrationRemoveDirectory($target);
        } else {
            unlink($target);
        }
    }
    rmdir($path);
}

$fixtures = __DIR__ . '/fixtures';
$staged = iskconStageContacts([
    ['source' => 'google-sheets', 'path' => $fixtures . '/google-sheets-contacts.csv'],
    ['source' => 'email-list', 'path' => $fixtures . '/email-list-contacts.csv'],
    ['source' => 'whatsapp', 'path' => $fixtures . '/whatsapp-contacts.csv'],
]);
$evidence = [
    ['source' => 'google-sheets', 'sha256' => str_repeat('1', 64), 'bytes' => 300, 'rows' => 2],
    ['source' => 'email-list', 'sha256' => str_repeat('2', 64), 'bytes' => 120, 'rows' => 1],
    ['source' => 'whatsapp', 'sha256' => str_repeat('3', 64), 'bytes' => 180, 'rows' => 2],
];
$hashKey = 'test-only-contact-migration-hash-key';
$preparedAt = new DateTimeImmutable('2026-08-20T22:00:00+00:00');
$parsedArguments = iskconParseContactMigrationArguments([
    'iskcon-contact-migration.php',
    '--input=google-sheets:.local/contact-imports/incoming/congregation.csv',
    '--commit',
]);
contactMigrationAssert(
    $parsedArguments['commit'] && count($parsedArguments['inputs']) === 1,
    'The migration command did not preserve its explicit commit choice.'
);
try {
    iskconParseContactMigrationArguments([
        'iskcon-contact-migration.php',
        '--input=google-sheets:.local/contact-imports/incoming/one.csv',
        '--input=google-sheets:.local/contact-imports/incoming/two.csv',
    ]);
    contactMigrationAssert(false, 'Ambiguous repeated source types were accepted.');
} catch (InvalidArgumentException) {
}
$planWithHold = buildContactMigrationPlan($staged, $evidence, $hashKey, 'Founding contacts', $preparedAt);

contactMigrationAssert($planWithHold['manifest']['counts']['hold'] === 1, 'The held contact was lost.');
contactMigrationAssert(count($planWithHold['submissions']) === 2, 'Held contacts did not stay out of the queue plan.');
contactMigrationAssert(
    !str_contains(json_encode($planWithHold['manifest'], JSON_THROW_ON_ERROR), 'radha.patel@example.com'),
    'The migration manifest contains contact information.'
);

$temporaryDirectory = sys_get_temp_dir() . '/iskcon-contact-migration-' . bin2hex(random_bytes(5));
mkdir($temporaryDirectory, 0700, true);
$queuePath = $temporaryDirectory . '/submissions.jsonl';
$ledgerPath = $temporaryDirectory . '/migration-batches.jsonl';
try {
    try {
        commitContactMigrationPlan(
            $planWithHold,
            new JsonlSubmissionStore($queuePath),
            new JsonlContactMigrationBatchStore($ledgerPath)
        );
        contactMigrationAssert(false, 'A migration batch with held contacts was committed.');
    } catch (ContactMigrationException) {
    }
    contactMigrationAssert(!is_file($queuePath), 'A rejected migration changed the review queue.');

    $readyStaged = $staged;
    $readyStaged['review'] = array_values(array_filter(
        $readyStaged['review'],
        static fn (array $row): bool => $row['Status'] !== 'hold'
    ));
    $readyStaged['summary']['hold'] = 0;
    $readyStaged['summary']['uniqueContacts'] = 2;
    $plan = buildContactMigrationPlan($readyStaged, array_reverse($evidence), $hashKey, 'Founding contacts', $preparedAt);
    contactMigrationAssert(
        $plan['manifest']['batchId'] === $planWithHold['manifest']['batchId'],
        'Input order changed the stable migration batch ID.'
    );
    contactMigrationAssert(
        $plan['submissions'][0]['source'] === 'contact_migration'
        && in_array('contact_migration', $plan['submissions'][0]['reviewFlags'], true),
        'A migration record was not visibly marked for human review.'
    );

    $queue = new JsonlSubmissionStore($queuePath);
    $batches = new JsonlContactMigrationBatchStore($ledgerPath);
    $firstCommit = commitContactMigrationPlan($plan, $queue, $batches);
    $secondCommit = commitContactMigrationPlan($plan, $queue, $batches);
    contactMigrationAssert(
        $firstCommit === ['queued' => 2, 'alreadyQueued' => 0, 'batchRecorded' => true],
        'The first migration commit did not queue exactly one copy of each contact.'
    );
    contactMigrationAssert(
        $secondCommit === ['queued' => 0, 'alreadyQueued' => 2, 'batchRecorded' => false]
        && count($queue->all()) === 2,
        'Repeating the same migration batch created duplicates.'
    );

    $migrationSubmission = $queue->all()[1];
    contactMigrationAssert(
        $migrationSubmission['consent']['whatsApp'] === 'unknown',
        'Unknown legacy consent was changed instead of preserved.'
    );
    $decisions = new JsonlReviewDecisionStore($temporaryDirectory . '/decisions.jsonl');
    $decision = $decisions->append(
        $migrationSubmission['id'],
        'approved',
        'Consent remains unknown; do not message without later opt-in.',
        1,
        $preparedAt,
        static fn (): string => '44444444-4444-4444-8444-444444444444'
    );
    $assertion = createContactImportAssertion(
        $migrationSubmission,
        $decision,
        1,
        'test-review-sso-key-that-is-long-enough-for-use',
        2000,
        static fn (): string => 'abcdefabcdefabcdefabcdefabcdefab'
    );
    [$payload] = explode('.', $assertion);
    $claims = json_decode(base64UrlDecode($payload), true, 32, JSON_THROW_ON_ERROR);
    contactMigrationAssert(
        $claims['origin']['type'] === 'contact_migration'
        && $claims['origin']['migrationBatchId'] === $plan['manifest']['batchId']
        && $claims['consent']['whatsApp'] === 'unknown',
        'The signed one-contact handoff lost migration provenance or consent.'
    );
} finally {
    contactMigrationRemoveDirectory($temporaryDirectory);
}

echo "ISKCON contact migration tests passed.\n";
