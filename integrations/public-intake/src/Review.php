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
const REVIEW_DECISIONS = ['approved', 'hold'];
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

/** @param array<string, array<string, mixed>> $latestDecisions */
function reviewStatusForSubmission(array $submission, array $latestDecisions): string
{
    $id = strtolower((string) ($submission['id'] ?? ''));
    $decision = (string) ($latestDecisions[$id]['decision'] ?? '');

    return in_array($decision, REVIEW_DECISIONS, true) ? $decision : 'pending';
}

/**
 * @param array<int, array<string, mixed>> $submissions
 * @param array<string, array<string, mixed>> $latestDecisions
 * @return array{pending: int, approved: int, hold: int, total: int}
 */
function reviewCounts(array $submissions, array $latestDecisions): array
{
    $counts = ['pending' => 0, 'approved' => 0, 'hold' => 0, 'total' => count($submissions)];
    foreach ($submissions as $submission) {
        $counts[reviewStatusForSubmission($submission, $latestDecisions)]++;
    }

    return $counts;
}

/**
 * @param array<int, array<string, mixed>> $submissions
 * @param array<string, array<string, mixed>> $latestDecisions
 * @return array<int, array<string, string>>
 */
function approvedIntakeExportRows(array $submissions, array $latestDecisions): array
{
    $rows = [];
    foreach ($submissions as $submission) {
        if (
            ($submission['source'] ?? '') !== 'website'
            || ($submission['status'] ?? '') !== 'pending_review'
            || reviewStatusForSubmission($submission, $latestDecisions) !== 'approved'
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
