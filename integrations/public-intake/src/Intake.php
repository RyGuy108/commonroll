<?php

declare(strict_types=1);

namespace Iskcon\PublicIntake;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use RuntimeException;

const INTAKE_SCHEMA_VERSION = 1;
const INTAKE_CONSENT_NOTICE_VERSION = '2026-08-18';
const INTAKE_INTERESTS = [
    'events',
    'newsletter',
    'classes',
    'volunteering',
    'children-youth',
    'bhakti-vriksha',
];

final class ValidationException extends RuntimeException
{
    /** @param array<string, string> $errors */
    public function __construct(private readonly array $errors)
    {
        parent::__construct('The intake submission is invalid.');
    }

    /** @return array<string, string> */
    public function errors(): array
    {
        return $this->errors;
    }
}

function cleanText(mixed $value, int $maximumLength): string
{
    if (!is_scalar($value) && $value !== null) {
        return '';
    }

    $text = strip_tags((string) $value);
    $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? '';
    $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);

    return mb_substr($text, 0, $maximumLength);
}

function checkboxValue(mixed $value): bool
{
    if (is_bool($value)) {
        return $value;
    }

    if (!is_scalar($value) && $value !== null) {
        return false;
    }

    return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
}

function normalizeEmail(mixed $value): ?string
{
    $email = strtolower(cleanText($value, 254));
    if ($email === '') {
        return '';
    }

    return filter_var($email, FILTER_VALIDATE_EMAIL) === false ? null : $email;
}

function normalizePhone(mixed $value): ?string
{
    $phone = cleanText($value, 40);
    if ($phone === '') {
        return '';
    }

    $hasPlus = str_starts_with($phone, '+');
    $digits = preg_replace('/\D+/', '', $phone) ?? '';
    if (strlen($digits) === 10) {
        return '+1' . $digits;
    }
    if (strlen($digits) === 11 && str_starts_with($digits, '1')) {
        return '+' . $digits;
    }
    if ($hasPlus && strlen($digits) >= 8 && strlen($digits) <= 15) {
        return '+' . $digits;
    }

    return null;
}

/** @return array<int, string> */
function normalizeInterests(mixed $value): array
{
    $values = is_array($value) ? $value : [$value];
    $interests = [];
    foreach ($values as $interest) {
        $normalized = strtolower(cleanText($interest, 40));
        if (in_array($normalized, INTAKE_INTERESTS, true)) {
            $interests[$normalized] = true;
        }
    }

    return array_keys($interests);
}

function uuidV4(): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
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

/**
 * @param array<string, mixed> $input
 * @param null|callable(): string $idFactory
 * @return array<string, mixed>
 */
function buildSubmission(
    array $input,
    string $hashKey,
    ?DateTimeImmutable $now = null,
    ?callable $idFactory = null
): array {
    if (strlen($hashKey) < 16) {
        throw new RuntimeException('The intake hash key must contain at least 16 characters.');
    }

    $firstName = cleanText($input['firstName'] ?? '', 100);
    $lastName = cleanText($input['lastName'] ?? '', 100);
    $email = normalizeEmail($input['email'] ?? '');
    $mobilePhone = normalizePhone($input['mobilePhone'] ?? '');
    $emailConsent = checkboxValue($input['emailConsent'] ?? false);
    $whatsAppConsent = checkboxValue($input['whatsAppConsent'] ?? false);
    $privacyAcknowledged = checkboxValue($input['privacyAcknowledged'] ?? false);

    $errors = [];
    if ($firstName === '') {
        $errors['firstName'] = 'First name is required.';
    }
    if ($lastName === '') {
        $errors['lastName'] = 'Last name is required.';
    }
    if ($email === null) {
        $errors['email'] = 'Enter a valid email address.';
        $email = '';
    }
    if ($mobilePhone === null) {
        $errors['mobilePhone'] = 'Enter a valid phone number, including the country code when outside the U.S.';
        $mobilePhone = '';
    }
    if ($email === '' && $mobilePhone === '') {
        $errors['contact'] = 'Provide an email address or mobile phone number.';
    }
    if ($emailConsent && $email === '') {
        $errors['emailConsent'] = 'An email address is required for email updates.';
    }
    if ($whatsAppConsent && $mobilePhone === '') {
        $errors['whatsAppConsent'] = 'A mobile phone number is required for WhatsApp updates.';
    }
    if (!$privacyAcknowledged) {
        $errors['privacyAcknowledged'] = 'Acknowledge the privacy notice before submitting.';
    }
    if ($errors !== []) {
        throw new ValidationException($errors);
    }

    $submittedAt = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone('UTC'));
    $identifiers = [];
    if ($email !== '') {
        $identifiers[] = 'email:' . $email;
    }
    if ($mobilePhone !== '') {
        $identifiers[] = 'phone:' . $mobilePhone;
    }
    sort($identifiers);

    return [
        'schemaVersion' => INTAKE_SCHEMA_VERSION,
        'id' => ($idFactory ?? fn (): string => uuidV4())(),
        'status' => 'pending_review',
        'submittedAt' => $submittedAt->format(DATE_ATOM),
        'source' => 'website',
        'contactFingerprint' => hash_hmac('sha256', implode('|', $identifiers), $hashKey),
        'contact' => [
            'firstName' => $firstName,
            'lastName' => $lastName,
            'email' => $email,
            'mobilePhone' => $mobilePhone,
        ],
        'consent' => [
            'email' => $emailConsent ? 'confirmed' : 'declined',
            'whatsApp' => $whatsAppConsent ? 'confirmed' : 'declined',
            'privacyAcknowledged' => true,
            'noticeVersion' => INTAKE_CONSENT_NOTICE_VERSION,
            'capturedAt' => $submittedAt->format(DATE_ATOM),
        ],
        'interests' => normalizeInterests($input['interests'] ?? []),
        'notes' => cleanText($input['notes'] ?? '', 1000),
        'metadata' => [
            'sourcePage' => cleanText($input['sourcePage'] ?? '', 255),
        ],
        'reviewFlags' => [],
    ];
}

final class JsonlSubmissionStore
{
    public function __construct(private readonly string $path)
    {
    }

    /** @param array<string, mixed> $submission
     *  @return array<string, mixed>
     */
    public function append(array $submission): array
    {
        $this->prepareDirectory();
        $handle = fopen($this->path, 'c+b');
        if ($handle === false) {
            throw new RuntimeException('Unable to open the private intake queue.');
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException('Unable to lock the private intake queue.');
            }

            if ($this->containsId($handle, (string) ($submission['id'] ?? ''))) {
                throw new RuntimeException('The private intake queue already contains this submission ID.');
            }

            $duplicateId = $this->findFingerprint($handle, (string) $submission['contactFingerprint']);
            if ($duplicateId !== null) {
                $submission['reviewFlags'][] = 'possible_duplicate';
                $submission['possibleDuplicateOf'] = $duplicateId;
            }

            fseek($handle, 0, SEEK_END);
            $line = json_encode($submission, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
            if (fwrite($handle, $line) !== strlen($line) || !fflush($handle)) {
                throw new RuntimeException('Unable to save the intake submission.');
            }
            flock($handle, LOCK_UN);
        } catch (JsonException $error) {
            throw new RuntimeException('Unable to encode the intake submission.', 0, $error);
        } finally {
            fclose($handle);
        }

        chmod($this->path, 0600);
        return $submission;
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
            throw new RuntimeException('Unable to read the private intake queue.');
        }
        try {
            while (($line = fgets($handle)) !== false) {
                if (trim($line) === '') {
                    continue;
                }
                $record = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
                if (is_array($record)) {
                    $records[] = $record;
                }
            }
        } catch (JsonException $error) {
            throw new RuntimeException('The private intake queue contains invalid JSON.', 0, $error);
        } finally {
            fclose($handle);
        }

        return $records;
    }

    private function prepareDirectory(): void
    {
        $directory = dirname($this->path);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create the private intake directory.');
        }
        chmod($directory, 0700);
    }

    /** @param resource $handle */
    private function containsId($handle, string $id): bool
    {
        rewind($handle);
        while (($line = fgets($handle)) !== false) {
            if (trim($line) === '') {
                continue;
            }
            try {
                $record = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $error) {
                throw new RuntimeException('The private intake queue contains invalid JSON.', 0, $error);
            }
            if (is_array($record) && hash_equals((string) ($record['id'] ?? ''), $id)) {
                return true;
            }
        }

        return false;
    }

    /** @param resource $handle */
    private function findFingerprint($handle, string $fingerprint): ?string
    {
        rewind($handle);
        $duplicateId = null;
        while (($line = fgets($handle)) !== false) {
            if (trim($line) === '') {
                continue;
            }
            try {
                $record = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $error) {
                throw new RuntimeException('The private intake queue contains invalid JSON.', 0, $error);
            }
            if (
                is_array($record)
                && hash_equals((string) ($record['contactFingerprint'] ?? ''), $fingerprint)
            ) {
                $duplicateId = (string) ($record['id'] ?? 'unknown');
            }
        }

        return $duplicateId;
    }
}

final class FileRateLimiter
{
    public function __construct(
        private readonly string $path,
        private readonly string $hashKey
    ) {
    }

    public function allow(string $identity, int $maximumAttempts, int $windowSeconds, ?int $now = null): bool
    {
        if ($maximumAttempts < 1 || $windowSeconds < 1) {
            throw new RuntimeException('Rate-limit settings must be positive.');
        }

        $directory = dirname($this->path);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create the private rate-limit directory.');
        }
        chmod($directory, 0700);

        $handle = fopen($this->path, 'c+b');
        if ($handle === false) {
            throw new RuntimeException('Unable to open the private rate-limit store.');
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException('Unable to lock the private rate-limit store.');
            }
            $contents = stream_get_contents($handle);
            $state = $contents === '' ? [] : json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($state)) {
                $state = [];
            }

            $timestamp = $now ?? time();
            $cutoff = $timestamp - $windowSeconds;
            foreach ($state as $stateKey => $stateAttempts) {
                $activeAttempts = array_values(array_filter(
                    is_array($stateAttempts) ? $stateAttempts : [],
                    fn (mixed $attempt): bool => is_int($attempt) && $attempt > $cutoff
                ));
                if ($activeAttempts === []) {
                    unset($state[$stateKey]);
                } else {
                    $state[$stateKey] = $activeAttempts;
                }
            }

            $key = hash_hmac('sha256', $identity === '' ? 'unknown' : $identity, $this->hashKey);
            $attempts = is_array($state[$key] ?? null) ? $state[$key] : [];
            $allowed = count($attempts) < $maximumAttempts;
            if ($allowed) {
                $attempts[] = $timestamp;
            }
            $state[$key] = $attempts;

            rewind($handle);
            ftruncate($handle, 0);
            fwrite($handle, json_encode($state, JSON_THROW_ON_ERROR));
            fflush($handle);
            flock($handle, LOCK_UN);
        } catch (JsonException $error) {
            throw new RuntimeException('Unable to update the private rate-limit store.', 0, $error);
        } finally {
            fclose($handle);
        }

        chmod($this->path, 0600);
        return $allowed;
    }
}
