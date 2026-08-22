<?php

declare(strict_types=1);

namespace ChurchCRM\Plugins\IskconCommunications;

use DateTimeImmutable;
use InvalidArgumentException;
use RuntimeException;

/**
 * Exercises the delivery lifecycle without connecting to a provider.
 *
 * Sandbox checks use only reserved fictional identifiers. The ledger never
 * stores a recipient address or phone number and cannot send a message.
 */
final class SandboxDeliveryLedger
{
    public function __construct(
        private readonly string $eventPath,
        private readonly string $hashKey,
        private readonly string $mode
    ) {
        if ($eventPath === '' || !str_starts_with($eventPath, '/') || strlen($hashKey) < 32) {
            throw new RuntimeException('Communication delivery storage is not configured safely.');
        }
    }

    /** @return array{duplicate: bool, channel: string, status: string, recordedAt: string} */
    public function runSelfCheck(string $channel, string $idempotencyKey, ?DateTimeImmutable $now = null): array
    {
        if ($this->mode !== 'sandbox') {
            throw new RuntimeException('Sandbox delivery checks are disabled in this environment.');
        }
        if (!in_array($channel, AudienceBuilder::CHANNELS, true)) {
            throw new InvalidArgumentException('Select email or WhatsApp.');
        }
        if (preg_match('/^[a-z0-9][a-z0-9._:-]{7,120}$/', $idempotencyKey) !== 1) {
            throw new InvalidArgumentException('The sandbox idempotency key is invalid.');
        }
        $keyHash = hash_hmac('sha256', $channel . "\n" . $idempotencyKey, $this->hashKey);
        $instant = $now ?? new DateTimeImmutable('now');
        $recordedAt = $instant->format(DATE_ATOM);
        $checkId = self::uuidV4();
        $queued = [
            'schema' => 1,
            'type' => 'sandbox.queued',
            'eventId' => self::uuidV4(),
            'checkId' => $checkId,
            'channel' => $channel,
            'keyHash' => $keyHash,
            'recordedAt' => $recordedAt,
        ];
        $accepted = [
            'schema' => 1,
            'type' => 'sandbox.accepted',
            'eventId' => self::uuidV4(),
            'checkId' => $checkId,
            'channel' => $channel,
            'keyHash' => $keyHash,
            'providerReceiptHash' => hash_hmac('sha256', 'sandbox-receipt:' . $checkId, $this->hashKey),
            'recordedAt' => $recordedAt,
        ];
        $stored = $this->appendLifecycleIfAbsent($queued, $accepted);
        if (!$stored['created']) {
            return [
                'duplicate' => true,
                'channel' => $channel,
                'status' => 'sandbox.accepted',
                'recordedAt' => $stored['recordedAt'],
            ];
        }

        return [
            'duplicate' => false,
            'channel' => $channel,
            'status' => 'sandbox.accepted',
            'recordedAt' => $recordedAt,
        ];
    }

    /** @return array{checks: int, email: int, whatsapp: int, lastRecordedAt: string} */
    public function summary(): array
    {
        $summary = ['checks' => 0, 'email' => 0, 'whatsapp' => 0, 'lastRecordedAt' => ''];
        foreach ($this->events() as $event) {
            if (($event['type'] ?? '') !== 'sandbox.accepted') {
                continue;
            }
            $channel = (string) ($event['channel'] ?? '');
            if (!in_array($channel, AudienceBuilder::CHANNELS, true)) {
                continue;
            }
            $summary['checks']++;
            $summary[$channel]++;
            $recordedAt = (string) ($event['recordedAt'] ?? '');
            if ($recordedAt > $summary['lastRecordedAt']) {
                $summary['lastRecordedAt'] = $recordedAt;
            }
        }

        return $summary;
    }

    /** @return array<int, array<string, mixed>> */
    private function events(): array
    {
        if (!is_file($this->eventPath)) {
            return [];
        }
        if (is_link($this->eventPath) || !is_readable($this->eventPath)) {
            throw new RuntimeException('Communication delivery storage is unavailable.');
        }
        $lines = file($this->eventPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            throw new RuntimeException('Communication delivery storage could not be read.');
        }
        $events = [];
        foreach ($lines as $line) {
            $event = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($event)) {
                throw new RuntimeException('Communication delivery storage contains an invalid event.');
            }
            $events[] = $event;
        }
        return $events;
    }

    /**
     * @param array<string, mixed> $queued
     * @param array<string, mixed> $accepted
     * @return array{created: bool, recordedAt: string}
     */
    private function appendLifecycleIfAbsent(array $queued, array $accepted): array
    {
        $directory = dirname($this->eventPath);
        if ((!is_dir($directory) && !mkdir($directory, 0700, true)) || is_link($directory)) {
            throw new RuntimeException('Communication delivery storage directory is unavailable.');
        }
        if (is_link($this->eventPath)) {
            throw new RuntimeException('Communication delivery storage is unavailable.');
        }
        $handle = fopen($this->eventPath, 'c+b');
        if ($handle === false) {
            throw new RuntimeException('Communication delivery event could not be recorded.');
        }
        $result = ['created' => false, 'recordedAt' => ''];
        try {
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException('Communication delivery storage could not be locked.');
            }
            rewind($handle);
            while (($storedLine = fgets($handle)) !== false) {
                if (trim($storedLine) === '') {
                    continue;
                }
                $stored = json_decode($storedLine, true, 32, JSON_THROW_ON_ERROR);
                if (
                    is_array($stored)
                    && ($stored['keyHash'] ?? '') === ($accepted['keyHash'] ?? '')
                    && ($stored['type'] ?? '') === 'sandbox.accepted'
                ) {
                    $result['recordedAt'] = (string) ($stored['recordedAt'] ?? '');
                    break;
                }
            }
            if ($result['recordedAt'] === '') {
                fseek($handle, 0, SEEK_END);
                $payload = json_encode($queued, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n"
                    . json_encode($accepted, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
                if (fwrite($handle, $payload) !== strlen($payload) || !fflush($handle)) {
                    throw new RuntimeException('Communication delivery event could not be recorded.');
                }
                $result = ['created' => true, 'recordedAt' => (string) $accepted['recordedAt']];
            }
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
        chmod($this->eventPath, 0600);
        return $result;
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
