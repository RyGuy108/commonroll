<?php

declare(strict_types=1);

namespace Iskcon\PublicIntake;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use RuntimeException;

const CONTACT_MIGRATION_SCHEMA_VERSION = 1;
const CONTACT_MIGRATION_SOURCE = 'contact_migration';
const CONTACT_MIGRATION_SOURCE_LABELS = ['Google Sheets', 'Email List', 'WhatsApp', 'Website'];

final class ContactMigrationException extends RuntimeException
{
}

/**
 * Create a stable UUID from non-sensitive migration evidence. Re-running a
 * batch with the same source files therefore produces the same batch and
 * submission IDs instead of silently duplicating the review queue.
 */
function contactMigrationUuid(string $value): string
{
    $bytes = hex2bin(substr(hash('sha256', $value), 0, 32));
    if ($bytes === false) {
        throw new ContactMigrationException('The migration identifier could not be created.');
    }
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x50);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    $hex = bin2hex($bytes);

    return sprintf(
        '%s-%s-%s-%s-%s',
        substr($hex, 0, 8),
        substr($hex, 8, 4),
        substr($hex, 12, 4),
        substr($hex, 16, 4),
        substr($hex, 20)
    );
}

/** @return string[] */
function contactMigrationList(mixed $value, int $maximumItems = 20, int $maximumLength = 100): array
{
    $values = is_array($value) ? $value : explode(';', (string) $value);
    $clean = [];
    foreach ($values as $candidate) {
        $candidate = cleanText($candidate, $maximumLength);
        if ($candidate !== '') {
            $clean[$candidate] = true;
        }
        if (count($clean) >= $maximumItems) {
            break;
        }
    }

    return array_keys($clean);
}

/** @return string[] */
function contactMigrationSources(mixed $value): array
{
    $sources = contactMigrationList($value, count(CONTACT_MIGRATION_SOURCE_LABELS), 30);
    foreach ($sources as $source) {
        if (!in_array($source, CONTACT_MIGRATION_SOURCE_LABELS, true)) {
            throw new ContactMigrationException('A staged contact contains an unsupported source.');
        }
    }
    if ($sources === []) {
        throw new ContactMigrationException('A staged contact is missing its source.');
    }

    return $sources;
}

/** @return string[] */
function contactMigrationSourceRows(mixed $value): array
{
    $sourceRows = contactMigrationList($value, 30, 60);
    foreach ($sourceRows as $sourceRow) {
        if (preg_match('/^(Google Sheets|Email List|WhatsApp|Website):(?:[2-9]|[1-9][0-9]+)$/', $sourceRow) !== 1) {
            throw new ContactMigrationException('A staged contact contains an invalid source-row reference.');
        }
    }
    if ($sourceRows === []) {
        throw new ContactMigrationException('A staged contact is missing its source-row reference.');
    }

    return $sourceRows;
}

/** @return string[] */
function contactMigrationIssues(mixed $value): array
{
    $issues = contactMigrationList($value, 30, 80);
    foreach ($issues as $issue) {
        if (preg_match('/^[a-z0-9_]+$/', $issue) !== 1) {
            throw new ContactMigrationException('A staged contact contains an invalid review issue.');
        }
    }

    return $issues;
}

/** @param array<int, array{source: string, sha256: string, bytes: int, rows: int}> $inputs */
function contactMigrationInputDigest(array $inputs): string
{
    $evidence = [];
    foreach ($inputs as $input) {
        $source = cleanText($input['source'] ?? '', 30);
        $sha256 = strtolower(cleanText($input['sha256'] ?? '', 64));
        $bytes = filter_var($input['bytes'] ?? null, FILTER_VALIDATE_INT);
        $rows = filter_var($input['rows'] ?? null, FILTER_VALIDATE_INT);
        if (
            !in_array($source, ['google-sheets', 'email-list', 'whatsapp', 'website'], true)
            || preg_match('/^[a-f0-9]{64}$/', $sha256) !== 1
            || !is_int($bytes)
            || $bytes < 1
            || !is_int($rows)
            || $rows < 0
        ) {
            throw new ContactMigrationException('Migration input evidence is invalid.');
        }
        $evidence[] = compact('source', 'sha256', 'bytes', 'rows');
    }
    if ($evidence === []) {
        throw new ContactMigrationException('At least one migration input is required.');
    }
    usort($evidence, static fn (array $left, array $right): int => strcmp(
        $left['source'] . '|' . $left['sha256'],
        $right['source'] . '|' . $right['sha256']
    ));

    return hash('sha256', json_encode($evidence, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
}

/**
 * @param array{review: array<int, array<string, string>>, summary: array<string, int>} $staged
 * @param array<int, array{source: string, sha256: string, bytes: int, rows: int}> $inputs
 * @return array{manifest: array<string, mixed>, submissions: array<int, array<string, mixed>>}
 */
function buildContactMigrationPlan(
    array $staged,
    array $inputs,
    string $hashKey,
    string $label = 'Initial contact migration',
    ?DateTimeImmutable $now = null
): array {
    if (strlen($hashKey) < 16) {
        throw new ContactMigrationException('The intake hash key must contain at least 16 characters.');
    }
    $label = cleanText($label, 100);
    if ($label === '') {
        throw new ContactMigrationException('A migration batch label is required.');
    }
    $inputDigest = contactMigrationInputDigest($inputs);
    $batchId = contactMigrationUuid('contact-migration-batch|' . $inputDigest);
    $preparedAt = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone('UTC'))
        ->format(DATE_ATOM);
    $submissions = [];

    foreach ($staged['review'] ?? [] as $row) {
        $status = strtolower(cleanText($row['Status'] ?? '', 20));
        if (!in_array($status, ['ready', 'review', 'hold'], true)) {
            throw new ContactMigrationException('A staged contact has an invalid status.');
        }
        if ($status === 'hold') {
            continue;
        }

        $firstName = cleanText($row['FirstName'] ?? '', 50);
        $lastName = cleanText($row['LastName'] ?? '', 50);
        $email = normalizeEmail($row['Email'] ?? '');
        $mobilePhone = normalizePhone($row['MobilePhone'] ?? '');
        if (
            $firstName === ''
            || $lastName === ''
            || $email === null
            || $mobilePhone === null
            || ($email === '' && $mobilePhone === '')
        ) {
            throw new ContactMigrationException('A non-held staged contact is invalid.');
        }

        $emailConsent = strtolower(cleanText($row['Email Consent'] ?? 'unknown', 20));
        $whatsAppConsent = strtolower(cleanText($row['WhatsApp Consent'] ?? 'unknown', 20));
        foreach ([$emailConsent, $whatsAppConsent] as $consent) {
            if (!in_array($consent, ['confirmed', 'declined', 'unknown'], true)) {
                throw new ContactMigrationException('A staged contact has an invalid consent value.');
            }
        }

        $identifiers = [];
        if ($email !== '') {
            $identifiers[] = 'email:' . $email;
        }
        if ($mobilePhone !== '') {
            $identifiers[] = 'phone:' . $mobilePhone;
        }
        sort($identifiers);
        $fingerprint = hash_hmac('sha256', implode('|', $identifiers), $hashKey);
        $sources = contactMigrationSources($row['Sources'] ?? '');
        $sourceRows = contactMigrationSourceRows($row['Source Rows'] ?? '');
        foreach ($sourceRows as $sourceRow) {
            [$sourceLabel] = explode(':', $sourceRow, 2);
            if (!in_array($sourceLabel, $sources, true)) {
                throw new ContactMigrationException('A source-row reference does not match the staged contact sources.');
            }
        }
        $issues = contactMigrationIssues($row['Issues'] ?? '');
        $reviewFlags = ['contact_migration'];
        foreach ($issues as $issue) {
            $reviewFlags[] = 'migration_' . $issue;
        }

        $submissions[] = [
            'schemaVersion' => INTAKE_SCHEMA_VERSION,
            'id' => contactMigrationUuid('contact-migration-submission|' . $batchId . '|' . $fingerprint),
            'status' => 'pending_review',
            'submittedAt' => $preparedAt,
            'source' => CONTACT_MIGRATION_SOURCE,
            'contactFingerprint' => $fingerprint,
            'contact' => [
                'firstName' => $firstName,
                'lastName' => $lastName,
                'email' => $email,
                'mobilePhone' => $mobilePhone,
            ],
            'consent' => [
                'email' => $emailConsent,
                'whatsApp' => $whatsAppConsent,
                'privacyAcknowledged' => false,
                'noticeVersion' => 'legacy-migration',
                'capturedAt' => '',
            ],
            'interests' => [],
            'notes' => '',
            'metadata' => [
                'migrationBatchId' => $batchId,
                'migrationLabel' => $label,
                'contactSources' => $sources,
                'sourceRows' => $sourceRows,
                'stagingStatus' => $status,
                'stagingIssues' => $issues,
            ],
            'reviewFlags' => array_values(array_unique($reviewFlags)),
        ];
    }

    $summary = $staged['summary'] ?? [];
    $manifest = [
        'schemaVersion' => CONTACT_MIGRATION_SCHEMA_VERSION,
        'batchId' => $batchId,
        'label' => $label,
        'inputDigest' => $inputDigest,
        'preparedAt' => $preparedAt,
        'inputs' => array_values($inputs),
        'counts' => [
            'inputRows' => (int) ($summary['inputRows'] ?? 0),
            'uniqueContacts' => (int) ($summary['uniqueContacts'] ?? 0),
            'duplicatesMerged' => (int) ($summary['duplicatesMerged'] ?? 0),
            'ready' => (int) ($summary['ready'] ?? 0),
            'review' => (int) ($summary['review'] ?? 0),
            'hold' => (int) ($summary['hold'] ?? 0),
            'queuedForReview' => count($submissions),
        ],
    ];

    return ['manifest' => $manifest, 'submissions' => $submissions];
}

final class JsonlContactMigrationBatchStore
{
    public function __construct(private readonly string $path)
    {
    }

    /** @param array<string, mixed> $manifest */
    public function appendIfNew(array $manifest): bool
    {
        $directory = dirname($this->path);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new ContactMigrationException('Unable to create the private migration directory.');
        }
        chmod($directory, 0700);
        $handle = fopen($this->path, 'c+b');
        if ($handle === false) {
            throw new ContactMigrationException('Unable to open the migration batch ledger.');
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                throw new ContactMigrationException('Unable to lock the migration batch ledger.');
            }
            rewind($handle);
            while (($line = fgets($handle)) !== false) {
                if (trim($line) === '') {
                    continue;
                }
                $existing = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
                if (
                    is_array($existing)
                    && hash_equals((string) ($existing['inputDigest'] ?? ''), (string) ($manifest['inputDigest'] ?? ''))
                ) {
                    flock($handle, LOCK_UN);
                    return false;
                }
            }
            fseek($handle, 0, SEEK_END);
            $line = json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
            if (fwrite($handle, $line) !== strlen($line) || !fflush($handle)) {
                throw new ContactMigrationException('Unable to record the migration batch.');
            }
            flock($handle, LOCK_UN);
        } catch (JsonException $error) {
            throw new ContactMigrationException('The migration batch ledger contains invalid JSON.', 0, $error);
        } finally {
            fclose($handle);
        }
        chmod($this->path, 0600);
        return true;
    }
}

/**
 * @param array{manifest: array<string, mixed>, submissions: array<int, array<string, mixed>>} $plan
 * @return array{queued: int, alreadyQueued: int, batchRecorded: bool}
 */
function commitContactMigrationPlan(
    array $plan,
    JsonlSubmissionStore $queue,
    JsonlContactMigrationBatchStore $batches
): array {
    $holdCount = (int) ($plan['manifest']['counts']['hold'] ?? 0);
    if ($holdCount > 0) {
        throw new ContactMigrationException(
            "Migration stopped: {$holdCount} contact(s) are on hold. Resolve them and prepare the batch again."
        );
    }

    $existingById = [];
    foreach ($queue->all() as $submission) {
        $id = strtolower((string) ($submission['id'] ?? ''));
        if ($id !== '') {
            $existingById[$id] = $submission;
        }
    }
    $queued = 0;
    $alreadyQueued = 0;
    foreach ($plan['submissions'] as $submission) {
        $id = strtolower((string) ($submission['id'] ?? ''));
        if (isset($existingById[$id])) {
            $existing = $existingById[$id];
            $existingMetadata = is_array($existing['metadata'] ?? null) ? $existing['metadata'] : [];
            $submissionMetadata = is_array($submission['metadata'] ?? null) ? $submission['metadata'] : [];
            if (
                !hash_equals(
                    (string) ($existing['contactFingerprint'] ?? ''),
                    (string) ($submission['contactFingerprint'] ?? '')
                )
                || !hash_equals(
                    (string) ($existingMetadata['migrationBatchId'] ?? ''),
                    (string) ($submissionMetadata['migrationBatchId'] ?? '')
                )
            ) {
                throw new ContactMigrationException(
                    'A queued submission ID conflicts with this migration batch. No further contacts were queued.'
                );
            }
            $alreadyQueued++;
            continue;
        }
        $queue->append($submission);
        $existingById[$id] = $submission;
        $queued++;
    }

    return [
        'queued' => $queued,
        'alreadyQueued' => $alreadyQueued,
        'batchRecorded' => $batches->appendIfNew($plan['manifest']),
    ];
}
