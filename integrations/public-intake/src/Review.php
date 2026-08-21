<?php

declare(strict_types=1);

namespace Iskcon\PublicIntake;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use RuntimeException;

const REVIEW_SCHEMA_VERSION = 1;
const REVIEW_ASSERTION_ISSUER = 'iskcon-round-rock-crm';
const REVIEW_ASSERTION_AUDIENCE = 'iskcon-public-intake-review';
const CONTACT_IMPORT_ASSERTION_ISSUER = 'iskcon-public-intake-review';
const CONTACT_IMPORT_ASSERTION_AUDIENCE = 'iskcon-churchcrm-contact-import';
const CONTACT_IMPORT_RECEIPT_ISSUER = 'iskcon-round-rock-crm';
const CONTACT_IMPORT_RECEIPT_AUDIENCE = 'iskcon-public-intake-import-receipt';
const REVIEW_DECISIONS = ['approved', 'hold'];
const CONTACT_IMPORT_OUTCOMES = ['created', 'linked_existing'];
const REVIEW_EXPORT_HEADERS = [
    'First Name',
    'Last Name',
    'Email',
    'Mobile Phone',
    'Email Consent',
    'WhatsApp Consent',
    'Interests',
    'Submission ID',
    'Submitted At',
    'Review Flags',
];

final class ReviewAuthenticationException extends RuntimeException
{
}

final class ReviewValidationException extends RuntimeException
{
}

final class ContactImportException extends RuntimeException
{
}

function base64UrlEncode(string $value): string
{
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

function base64UrlDecode(string $value): string
{
    if ($value === '' || preg_match('/^[A-Za-z0-9_-]+$/', $value) !== 1) {
        throw new ReviewAuthenticationException('The review assertion is malformed.');
    }

    $padding = (4 - strlen($value) % 4) % 4;
    $decoded = base64_decode(strtr($value . str_repeat('=', $padding), '-_', '+/'), true);
    if ($decoded === false || !hash_equals($value, base64UrlEncode($decoded))) {
        throw new ReviewAuthenticationException('The review assertion is malformed.');
    }

    return $decoded;
}

/** @return array{v: int, iss: string, aud: string, sub: string, iat: int, exp: int, jti: string} */
function verifyReviewAssertion(string $assertion, string $key, ?int $now = null): array
{
    if (strlen($key) < 32) {
        throw new ReviewAuthenticationException('Review access is not configured.');
    }

    $parts = explode('.', $assertion);
    if (count($parts) !== 2) {
        throw new ReviewAuthenticationException('The review assertion is malformed.');
    }

    [$encodedPayload, $encodedSignature] = $parts;
    $expectedSignature = base64UrlEncode(hash_hmac('sha256', $encodedPayload, $key, true));
    if (!hash_equals($expectedSignature, $encodedSignature)) {
        throw new ReviewAuthenticationException('The review assertion signature is invalid.');
    }

    try {
        $claims = json_decode(base64UrlDecode($encodedPayload), true, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException $error) {
        throw new ReviewAuthenticationException('The review assertion payload is invalid.', 0, $error);
    }
    if (!is_array($claims)) {
        throw new ReviewAuthenticationException('The review assertion payload is invalid.');
    }

    $timestamp = $now ?? time();
    $version = filter_var($claims['v'] ?? null, FILTER_VALIDATE_INT);
    $issuedAt = filter_var($claims['iat'] ?? null, FILTER_VALIDATE_INT);
    $expiresAt = filter_var($claims['exp'] ?? null, FILTER_VALIDATE_INT);
    $subject = (string) ($claims['sub'] ?? '');
    $nonce = (string) ($claims['jti'] ?? '');

    if (
        $version !== REVIEW_SCHEMA_VERSION
        || ($claims['iss'] ?? '') !== REVIEW_ASSERTION_ISSUER
        || ($claims['aud'] ?? '') !== REVIEW_ASSERTION_AUDIENCE
        || preg_match('/^[1-9][0-9]*$/', $subject) !== 1
        || !is_int($issuedAt)
        || !is_int($expiresAt)
        || $issuedAt > $timestamp + 30
        || $expiresAt < $timestamp
        || $expiresAt <= $issuedAt
        || $expiresAt - $issuedAt > 120
        || preg_match('/^[a-f0-9]{32}$/', $nonce) !== 1
    ) {
        throw new ReviewAuthenticationException('The review assertion claims are invalid or expired.');
    }

    return [
        'v' => REVIEW_SCHEMA_VERSION,
        'iss' => REVIEW_ASSERTION_ISSUER,
        'aud' => REVIEW_ASSERTION_AUDIENCE,
        'sub' => $subject,
        'iat' => $issuedAt,
        'exp' => $expiresAt,
        'jti' => $nonce,
    ];
}

/**
 * Create the short-lived, signed handoff for one approved contact. The signed
 * payload is posted directly to ChurchCRM and is never placed in a URL.
 *
 * @param array<string, mixed> $submission
 * @param array<string, mixed> $decision
 */
function createContactImportAssertion(
    array $submission,
    array $decision,
    int $reviewerId,
    string $key,
    ?int $now = null,
    ?callable $idFactory = null
): string {
    if (strlen($key) < 32 || $reviewerId < 1) {
        throw new ContactImportException('Contact import is not configured.');
    }

    $submissionId = strtolower((string) ($submission['id'] ?? ''));
    $decisionSubmissionId = strtolower((string) ($decision['submissionId'] ?? ''));
    $source = (string) ($submission['source'] ?? '');
    if (
        preg_match('/^[a-f0-9-]{36}$/', $submissionId) !== 1
        || $decisionSubmissionId !== $submissionId
        || ($decision['decision'] ?? '') !== 'approved'
        || !in_array($source, ['website', 'contact_migration'], true)
        || ($submission['status'] ?? '') !== 'pending_review'
    ) {
        throw new ContactImportException('Only an approved contact intake record can be imported.');
    }

    $contact = is_array($submission['contact'] ?? null) ? $submission['contact'] : [];
    $consent = is_array($submission['consent'] ?? null) ? $submission['consent'] : [];
    $firstName = cleanText($contact['firstName'] ?? '', 100);
    $lastName = cleanText($contact['lastName'] ?? '', 100);
    $email = normalizeEmail($contact['email'] ?? '');
    $mobilePhone = normalizePhone($contact['mobilePhone'] ?? '');
    if (
        $firstName === ''
        || $lastName === ''
        || $email === null
        || $mobilePhone === null
        || ($email === '' && $mobilePhone === '')
    ) {
        throw new ContactImportException('The approved contact is not valid for ChurchCRM import.');
    }

    $emailConsent = cleanText($consent['email'] ?? 'unknown', 20);
    $whatsAppConsent = cleanText($consent['whatsApp'] ?? 'unknown', 20);
    $allowedConsent = $source === 'website'
        ? ['confirmed', 'declined']
        : ['confirmed', 'declined', 'unknown'];
    if (!in_array($emailConsent, $allowedConsent, true) || !in_array($whatsAppConsent, $allowedConsent, true)) {
        throw new ContactImportException('The approved contact has an invalid consent value.');
    }

    $origin = [
        'type' => $source,
        'contactSources' => ['Website'],
        'migrationBatchId' => '',
        'sourceRows' => [],
    ];
    if ($source === 'contact_migration') {
        $metadata = is_array($submission['metadata'] ?? null) ? $submission['metadata'] : [];
        $migrationBatchId = strtolower(cleanText($metadata['migrationBatchId'] ?? '', 36));
        $contactSources = contactMigrationSources($metadata['contactSources'] ?? []);
        $sourceRows = contactMigrationSourceRows($metadata['sourceRows'] ?? []);
        if (preg_match('/^[a-f0-9-]{36}$/', $migrationBatchId) !== 1) {
            throw new ContactImportException('The approved migration contact is missing valid batch provenance.');
        }
        $origin = [
            'type' => 'contact_migration',
            'contactSources' => $contactSources,
            'migrationBatchId' => $migrationBatchId,
            'sourceRows' => $sourceRows,
        ];
    }

    $issuedAt = $now ?? time();
    $claims = [
        'v' => REVIEW_SCHEMA_VERSION,
        'iss' => CONTACT_IMPORT_ASSERTION_ISSUER,
        'aud' => CONTACT_IMPORT_ASSERTION_AUDIENCE,
        'sub' => (string) $reviewerId,
        'iat' => $issuedAt,
        'exp' => $issuedAt + 120,
        'jti' => ($idFactory ?? static fn (): string => bin2hex(random_bytes(16)))(),
        'submissionId' => $submissionId,
        'approvedDecisionId' => strtolower((string) ($decision['id'] ?? '')),
        'submittedAt' => cleanText($submission['submittedAt'] ?? '', 40),
        'contact' => [
            'firstName' => $firstName,
            'lastName' => $lastName,
            'email' => $email,
            'mobilePhone' => $mobilePhone,
        ],
        'consent' => [
            'email' => $emailConsent,
            'whatsApp' => $whatsAppConsent,
        ],
        'interests' => normalizeInterests($submission['interests'] ?? []),
        'origin' => $origin,
    ];

    $payload = base64UrlEncode(json_encode($claims, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    $signature = base64UrlEncode(hash_hmac('sha256', $payload, $key, true));

    return $payload . '.' . $signature;
}

/**
 * Verify the signed result returned by ChurchCRM after a create or link.
 *
 * @return array{v: int, iss: string, aud: string, sub: string, iat: int, exp: int, jti: string, submissionId: string, personId: int, outcome: string}
 */
function verifyContactImportReceiptAssertion(string $assertion, string $key, ?int $now = null): array
{
    if (strlen($key) < 32) {
        throw new ContactImportException('Contact import is not configured.');
    }

    $parts = explode('.', $assertion);
    if (count($parts) !== 2) {
        throw new ContactImportException('The import receipt is malformed.');
    }
    [$encodedPayload, $encodedSignature] = $parts;
    $expectedSignature = base64UrlEncode(hash_hmac('sha256', $encodedPayload, $key, true));
    if (!hash_equals($expectedSignature, $encodedSignature)) {
        throw new ContactImportException('The import receipt signature is invalid.');
    }

    try {
        $claims = json_decode(base64UrlDecode($encodedPayload), true, 24, JSON_THROW_ON_ERROR);
    } catch (JsonException $error) {
        throw new ContactImportException('The import receipt payload is invalid.', 0, $error);
    } catch (ReviewAuthenticationException $error) {
        throw new ContactImportException('The import receipt payload is invalid.', 0, $error);
    }
    if (!is_array($claims)) {
        throw new ContactImportException('The import receipt payload is invalid.');
    }

    $timestamp = $now ?? time();
    $issuedAt = filter_var($claims['iat'] ?? null, FILTER_VALIDATE_INT);
    $expiresAt = filter_var($claims['exp'] ?? null, FILTER_VALIDATE_INT);
    $personId = filter_var($claims['personId'] ?? null, FILTER_VALIDATE_INT);
    $reviewerId = (string) ($claims['sub'] ?? '');
    $nonce = (string) ($claims['jti'] ?? '');
    $submissionId = strtolower((string) ($claims['submissionId'] ?? ''));
    $outcome = (string) ($claims['outcome'] ?? '');
    if (
        filter_var($claims['v'] ?? null, FILTER_VALIDATE_INT) !== REVIEW_SCHEMA_VERSION
        || ($claims['iss'] ?? '') !== CONTACT_IMPORT_RECEIPT_ISSUER
        || ($claims['aud'] ?? '') !== CONTACT_IMPORT_RECEIPT_AUDIENCE
        || preg_match('/^[1-9][0-9]*$/', $reviewerId) !== 1
        || !is_int($issuedAt)
        || !is_int($expiresAt)
        || $issuedAt > $timestamp + 30
        || $expiresAt < $timestamp
        || $expiresAt <= $issuedAt
        || $expiresAt - $issuedAt > 120
        || preg_match('/^[a-f0-9]{32}$/', $nonce) !== 1
        || preg_match('/^[a-f0-9-]{36}$/', $submissionId) !== 1
        || !is_int($personId)
        || $personId < 1
        || !in_array($outcome, CONTACT_IMPORT_OUTCOMES, true)
    ) {
        throw new ContactImportException('The import receipt claims are invalid or expired.');
    }

    return [
        'v' => REVIEW_SCHEMA_VERSION,
        'iss' => CONTACT_IMPORT_RECEIPT_ISSUER,
        'aud' => CONTACT_IMPORT_RECEIPT_AUDIENCE,
        'sub' => $reviewerId,
        'iat' => $issuedAt,
        'exp' => $expiresAt,
        'jti' => $nonce,
        'submissionId' => $submissionId,
        'personId' => $personId,
        'outcome' => $outcome,
    ];
}

final class JsonNonceStore
{
    public function __construct(private readonly string $path)
    {
    }

    public function consume(string $nonce, int $expiresAt, ?int $now = null): bool
    {
        $this->prepareDirectory();
        $handle = fopen($this->path, 'c+b');
        if ($handle === false) {
            throw new RuntimeException('Unable to open the private review nonce store.');
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException('Unable to lock the private review nonce store.');
            }

            $contents = stream_get_contents($handle);
            $state = $contents === '' ? [] : json_decode($contents, true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($state)) {
                $state = [];
            }

            $timestamp = $now ?? time();
            foreach ($state as $key => $expiry) {
                if (!is_int($expiry) || $expiry < $timestamp) {
                    unset($state[$key]);
                }
            }

            $nonceKey = hash('sha256', $nonce);
            $consumed = array_key_exists($nonceKey, $state);
            if (!$consumed) {
                $state[$nonceKey] = $expiresAt;
            }

            rewind($handle);
            ftruncate($handle, 0);
            $encoded = json_encode($state, JSON_THROW_ON_ERROR);
            if (fwrite($handle, $encoded) !== strlen($encoded) || !fflush($handle)) {
                throw new RuntimeException('Unable to update the private review nonce store.');
            }
            flock($handle, LOCK_UN);
        } catch (JsonException $error) {
            throw new RuntimeException('The private review nonce store contains invalid JSON.', 0, $error);
        } finally {
            fclose($handle);
        }

        chmod($this->path, 0600);
        return !$consumed;
    }

    private function prepareDirectory(): void
    {
        $directory = dirname($this->path);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create the private review directory.');
        }
        chmod($directory, 0700);
    }
}

final class JsonlReviewDecisionStore
{
    public function __construct(private readonly string $path)
    {
    }

    /**
     * @param null|callable(): string $idFactory
     * @return array<string, mixed>
     */
    public function append(
        string $submissionId,
        string $decision,
        string $note,
        int $reviewerId,
        ?DateTimeImmutable $now = null,
        ?callable $idFactory = null
    ): array {
        if (preg_match('/^[a-f0-9-]{36}$/i', $submissionId) !== 1) {
            throw new ReviewValidationException('Select a valid submission.');
        }
        if (!in_array($decision, REVIEW_DECISIONS, true)) {
            throw new ReviewValidationException('Select approve or hold.');
        }
        if ($reviewerId < 1) {
            throw new ReviewValidationException('A valid reviewer is required.');
        }

        $reviewedAt = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('UTC'));
        $record = [
            'schemaVersion' => REVIEW_SCHEMA_VERSION,
            'id' => ($idFactory ?? fn (): string => uuidV4())(),
            'submissionId' => strtolower($submissionId),
            'decision' => $decision,
            'note' => cleanText($note, 500),
            'reviewedAt' => $reviewedAt->format(DATE_ATOM),
            'reviewerId' => $reviewerId,
        ];

        $this->prepareDirectory();
        $handle = fopen($this->path, 'ab');
        if ($handle === false) {
            throw new RuntimeException('Unable to open the private review decision log.');
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException('Unable to lock the private review decision log.');
            }
            $line = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
            if (fwrite($handle, $line) !== strlen($line) || !fflush($handle)) {
                throw new RuntimeException('Unable to save the review decision.');
            }
            flock($handle, LOCK_UN);
        } catch (JsonException $error) {
            throw new RuntimeException('Unable to encode the review decision.', 0, $error);
        } finally {
            fclose($handle);
        }

        chmod($this->path, 0600);
        return $record;
    }

    /** @return array<int, array<string, mixed>> */
    public function all(): array
    {
        if (!is_file($this->path)) {
            return [];
        }

        $records = [];
        $handle = fopen($this->path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Unable to read the private review decision log.');
        }
        try {
            while (($line = fgets($handle)) !== false) {
                if (trim($line) === '') {
                    continue;
                }
                $record = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
                if (is_array($record)) {
                    $records[] = $record;
                }
            }
        } catch (JsonException $error) {
            throw new RuntimeException('The private review decision log contains invalid JSON.', 0, $error);
        } finally {
            fclose($handle);
        }

        return $records;
    }

    /** @return array<string, array<string, mixed>> */
    public function latestBySubmissionId(): array
    {
        $latest = [];
        foreach ($this->all() as $record) {
            $submissionId = strtolower((string) ($record['submissionId'] ?? ''));
            if ($submissionId !== '' && in_array($record['decision'] ?? '', REVIEW_DECISIONS, true)) {
                $latest[$submissionId] = $record;
            }
        }

        return $latest;
    }

    private function prepareDirectory(): void
    {
        $directory = dirname($this->path);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create the private review directory.');
        }
        chmod($directory, 0700);
    }
}

final class JsonlContactImportReceiptStore
{
    public function __construct(private readonly string $path)
    {
    }

    /**
     * @param array{sub: string, jti: string, submissionId: string, personId: int, outcome: string} $claims
     * @param null|callable(): string $idFactory
     * @return array<string, mixed>
     */
    public function append(
        array $claims,
        ?DateTimeImmutable $now = null,
        ?callable $idFactory = null
    ): array {
        $submissionId = strtolower((string) ($claims['submissionId'] ?? ''));
        $personId = filter_var($claims['personId'] ?? null, FILTER_VALIDATE_INT);
        $reviewerId = filter_var($claims['sub'] ?? null, FILTER_VALIDATE_INT);
        $outcome = (string) ($claims['outcome'] ?? '');
        $receiptNonce = (string) ($claims['jti'] ?? '');
        if (
            preg_match('/^[a-f0-9-]{36}$/', $submissionId) !== 1
            || !is_int($personId)
            || $personId < 1
            || !is_int($reviewerId)
            || $reviewerId < 1
            || !in_array($outcome, CONTACT_IMPORT_OUTCOMES, true)
            || preg_match('/^[a-f0-9]{32}$/', $receiptNonce) !== 1
        ) {
            throw new ContactImportException('The contact import receipt cannot be recorded.');
        }

        $importedAt = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('UTC'));
        $record = [
            'schemaVersion' => REVIEW_SCHEMA_VERSION,
            'id' => ($idFactory ?? fn (): string => uuidV4())(),
            'submissionId' => $submissionId,
            'personId' => $personId,
            'outcome' => $outcome,
            'importedAt' => $importedAt->format(DATE_ATOM),
            'reviewerId' => $reviewerId,
            'receiptNonceHash' => hash('sha256', $receiptNonce),
        ];

        $this->prepareDirectory();
        $handle = fopen($this->path, 'c+b');
        if ($handle === false) {
            throw new RuntimeException('Unable to open the private contact import log.');
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException('Unable to lock the private contact import log.');
            }
            $records = $this->readLocked($handle);
            foreach ($records as $existing) {
                if (($existing['receiptNonceHash'] ?? '') === $record['receiptNonceHash']) {
                    throw new ContactImportException('This contact import receipt was already recorded.');
                }
                if (strtolower((string) ($existing['submissionId'] ?? '')) === $submissionId) {
                    throw new ContactImportException('This website submission is already linked to ChurchCRM.');
                }
            }

            fseek($handle, 0, SEEK_END);
            $line = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
            if (fwrite($handle, $line) !== strlen($line) || !fflush($handle)) {
                throw new RuntimeException('Unable to save the contact import receipt.');
            }
            flock($handle, LOCK_UN);
        } catch (JsonException $error) {
            throw new RuntimeException('The private contact import log contains invalid JSON.', 0, $error);
        } finally {
            fclose($handle);
        }

        chmod($this->path, 0600);
        return $record;
    }

    /** @return array<int, array<string, mixed>> */
    public function all(): array
    {
        if (!is_file($this->path)) {
            return [];
        }
        $handle = fopen($this->path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Unable to read the private contact import log.');
        }
        try {
            if (!flock($handle, LOCK_SH)) {
                throw new RuntimeException('Unable to lock the private contact import log.');
            }
            $records = $this->readLocked($handle);
            flock($handle, LOCK_UN);
            return $records;
        } catch (JsonException $error) {
            throw new RuntimeException('The private contact import log contains invalid JSON.', 0, $error);
        } finally {
            fclose($handle);
        }
    }

    /** @return array<string, array<string, mixed>> */
    public function latestBySubmissionId(): array
    {
        $latest = [];
        foreach ($this->all() as $record) {
            $submissionId = strtolower((string) ($record['submissionId'] ?? ''));
            if ($submissionId !== '' && in_array($record['outcome'] ?? '', CONTACT_IMPORT_OUTCOMES, true)) {
                $latest[$submissionId] = $record;
            }
        }
        return $latest;
    }

    private function prepareDirectory(): void
    {
        $directory = dirname($this->path);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create the private contact import directory.');
        }
        chmod($directory, 0700);
    }

    /** @param resource $handle
     *  @return array<int, array<string, mixed>>
     */
    private function readLocked($handle): array
    {
        rewind($handle);
        $records = [];
        while (($line = fgets($handle)) !== false) {
            if (trim($line) === '') {
                continue;
            }
            $record = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
            if (is_array($record)) {
                $records[] = $record;
            }
        }
        return $records;
    }
}

/** @param array<string, array<string, mixed>> $latestDecisions */
function reviewStatusForSubmission(array $submission, array $latestDecisions): string
{
    $id = strtolower((string) ($submission['id'] ?? ''));
    $decision = (string) ($latestDecisions[$id]['decision'] ?? '');

    return in_array($decision, REVIEW_DECISIONS, true) ? $decision : 'pending';
}

/**
 * A later hold remains visible even if a contact was already imported; the
 * import receipt is retained separately so staff can correct the CRM record.
 *
 * @param array<string, array<string, mixed>> $latestDecisions
 * @param array<string, array<string, mixed>> $latestImports
 */
function reviewWorkflowStatusForSubmission(
    array $submission,
    array $latestDecisions,
    array $latestImports
): string {
    $decisionStatus = reviewStatusForSubmission($submission, $latestDecisions);
    $submissionId = strtolower((string) ($submission['id'] ?? ''));
    if ($decisionStatus === 'approved' && isset($latestImports[$submissionId])) {
        return 'imported';
    }
    return $decisionStatus;
}

/**
 * @param array<int, array<string, mixed>> $submissions
 * @param array<string, array<string, mixed>> $latestDecisions
 * @param array<string, array<string, mixed>> $latestImports
 * @return array{pending: int, approved: int, hold: int, imported: int, total: int}
 */
function reviewCounts(array $submissions, array $latestDecisions, array $latestImports = []): array
{
    $counts = ['pending' => 0, 'approved' => 0, 'hold' => 0, 'imported' => 0, 'total' => count($submissions)];
    foreach ($submissions as $submission) {
        $counts[reviewWorkflowStatusForSubmission($submission, $latestDecisions, $latestImports)]++;
    }

    return $counts;
}

/**
 * @param array<int, array<string, mixed>> $submissions
 * @param array<string, array<string, mixed>> $latestDecisions
 * @param array<string, array<string, mixed>> $latestImports
 * @return array<int, array<string, string>>
 */
function approvedIntakeExportRows(array $submissions, array $latestDecisions, array $latestImports = []): array
{
    $rows = [];
    foreach ($submissions as $submission) {
        if (
            ($submission['source'] ?? '') !== 'website'
            || ($submission['status'] ?? '') !== 'pending_review'
            || reviewStatusForSubmission($submission, $latestDecisions) !== 'approved'
            || isset($latestImports[strtolower((string) ($submission['id'] ?? ''))])
        ) {
            continue;
        }

        $contact = is_array($submission['contact'] ?? null) ? $submission['contact'] : [];
        $consent = is_array($submission['consent'] ?? null) ? $submission['consent'] : [];
        $interests = is_array($submission['interests'] ?? null) ? $submission['interests'] : [];
        $reviewFlags = is_array($submission['reviewFlags'] ?? null) ? $submission['reviewFlags'] : [];
        $rows[] = [
            'First Name' => cleanText($contact['firstName'] ?? '', 100),
            'Last Name' => cleanText($contact['lastName'] ?? '', 100),
            'Email' => cleanText($contact['email'] ?? '', 254),
            'Mobile Phone' => cleanText($contact['mobilePhone'] ?? '', 40),
            'Email Consent' => ucfirst(cleanText($consent['email'] ?? 'unknown', 20)),
            'WhatsApp Consent' => ucfirst(cleanText($consent['whatsApp'] ?? 'unknown', 20)),
            'Interests' => implode('; ', array_map('strval', $interests)),
            'Submission ID' => cleanText($submission['id'] ?? '', 36),
            'Submitted At' => cleanText($submission['submittedAt'] ?? '', 40),
            'Review Flags' => implode('; ', array_map('strval', $reviewFlags)),
        ];
    }

    return $rows;
}
