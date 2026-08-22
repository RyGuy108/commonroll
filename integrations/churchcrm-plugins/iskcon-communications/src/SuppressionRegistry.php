<?php

declare(strict_types=1);

namespace ChurchCRM\Plugins\IskconCommunications;

use DateTimeImmutable;
use InvalidArgumentException;
use RuntimeException;

/**
 * Append-only channel suppression storage.
 *
 * Contact details never enter the event file. A keyed digest lets the CRM
 * re-check a live address or phone number without making the stored values
 * usable as a contact list if the state file is exposed.
 */
final class SuppressionRegistry
{
    public function __construct(
        private readonly string $eventPath,
        private readonly string $hashKey
    ) {
        if ($eventPath === '' || !str_starts_with($eventPath, '/') || strlen($hashKey) < 32) {
            throw new RuntimeException('Communication suppression storage is not configured safely.');
        }
    }

    public function isSuppressed(string $channel, string $contact): bool
    {
        $contactKey = $this->contactKey($channel, $contact);
        foreach ($this->events() as $event) {
            if (($event['contactKey'] ?? '') === $contactKey && ($event['channel'] ?? '') === $channel) {
                return true;
            }
        }

        return false;
    }

    /** @return array{created: bool, eventId: string, channel: string, recordedAt: string} */
    public function suppress(
        string $channel,
        string $contact,
        string $reason,
        string $source,
        ?DateTimeImmutable $recordedAt = null
    ): array {
        $normalizedContact = AudienceBuilder::normalizeContact($channel, $contact);
        if ($normalizedContact === null || $normalizedContact === '') {
            throw new InvalidArgumentException('Enter a valid email address or WhatsApp phone number.');
        }
        $reason = $this->cleanText($reason, 180);
        $source = $this->cleanText($source, 80);
        if ($reason === '' || $source === '') {
            throw new InvalidArgumentException('A suppression reason and source are required.');
        }
        $instant = $recordedAt ?? new DateTimeImmutable('now');
        $event = [
            'schema' => 1,
            'type' => 'contact.suppressed',
            'eventId' => self::uuidV4(),
            'channel' => $channel,
            'contactKey' => $this->contactKey($channel, $normalizedContact),
            'reason' => $reason,
            'source' => $source,
            'recordedAt' => $instant->format(DATE_ATOM),
        ];
        if (!$this->appendIfAbsent($event)) {
            return [
                'created' => false,
                'eventId' => '',
                'channel' => $channel,
                'recordedAt' => '',
            ];
        }

        return [
            'created' => true,
            'eventId' => $event['eventId'],
            'channel' => $channel,
            'recordedAt' => $event['recordedAt'],
        ];
    }

    /** @return array{total: int, email: int, whatsapp: int, lastRecordedAt: string} */
    public function summary(): array
    {
        $summary = ['total' => 0, 'email' => 0, 'whatsapp' => 0, 'lastRecordedAt' => ''];
        $seen = [];
        foreach ($this->events() as $event) {
            $channel = (string) ($event['channel'] ?? '');
            $key = (string) ($event['contactKey'] ?? '');
            if (!in_array($channel, AudienceBuilder::CHANNELS, true) || $key === '') {
                continue;
            }
            $identity = $channel . ':' . $key;
            if (isset($seen[$identity])) {
                continue;
            }
            $seen[$identity] = true;
            $summary[$channel]++;
            $summary['total']++;
            $recordedAt = (string) ($event['recordedAt'] ?? '');
            if ($recordedAt > $summary['lastRecordedAt']) {
                $summary['lastRecordedAt'] = $recordedAt;
            }
        }

        return $summary;
    }

    private function contactKey(string $channel, string $contact): string
    {
        $normalizedContact = AudienceBuilder::normalizeContact($channel, $contact);
        if ($normalizedContact === null || $normalizedContact === '') {
            throw new InvalidArgumentException('The communication contact is invalid.');
        }

        return hash_hmac('sha256', $channel . "\n" . $normalizedContact, $this->hashKey);
    }

    /** @return array<int, array<string, mixed>> */
    private function events(): array
    {
        if (!is_file($this->eventPath)) {
            return [];
        }
        if (is_link($this->eventPath) || !is_readable($this->eventPath)) {
            throw new RuntimeException('Communication suppression storage is unavailable.');
        }
        $lines = file($this->eventPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            throw new RuntimeException('Communication suppression storage could not be read.');
        }
        $events = [];
        foreach ($lines as $line) {
            $event = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($event)) {
                throw new RuntimeException('Communication suppression storage contains an invalid event.');
            }
            $events[] = $event;
        }

        return $events;
    }

    /** @param array<string, mixed> $event */
    private function appendIfAbsent(array $event): bool
    {
        $directory = dirname($this->eventPath);
        if ((!is_dir($directory) && !mkdir($directory, 0700, true)) || is_link($directory)) {
            throw new RuntimeException('Communication suppression storage directory is unavailable.');
        }
        if (is_link($this->eventPath)) {
            throw new RuntimeException('Communication suppression storage is unavailable.');
        }
        $handle = fopen($this->eventPath, 'c+b');
        if ($handle === false) {
            throw new RuntimeException('Communication suppression event could not be recorded.');
        }
        $created = false;
        try {
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException('Communication suppression storage could not be locked.');
            }
            $alreadyStored = false;
            rewind($handle);
            while (($storedLine = fgets($handle)) !== false) {
                if (trim($storedLine) === '') {
                    continue;
                }
                $stored = json_decode($storedLine, true, 32, JSON_THROW_ON_ERROR);
                if (
                    is_array($stored)
                    && ($stored['contactKey'] ?? '') === ($event['contactKey'] ?? '')
                    && ($stored['channel'] ?? '') === ($event['channel'] ?? '')
                ) {
                    $alreadyStored = true;
                    break;
                }
            }
            if (!$alreadyStored) {
                fseek($handle, 0, SEEK_END);
                $line = json_encode($event, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
                if (fwrite($handle, $line) !== strlen($line) || !fflush($handle)) {
                    throw new RuntimeException('Communication suppression event could not be recorded.');
                }
                $created = true;
            }
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
        chmod($this->eventPath, 0600);
        return $created;
    }

    private function cleanText(string $value, int $maximumLength): string
    {
        $value = trim((string) preg_replace('/\s+/u', ' ', strip_tags($value)));
        return mb_substr($value, 0, $maximumLength);
    }

    private static function uuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
            . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }
}
