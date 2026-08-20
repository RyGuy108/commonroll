<?php

declare(strict_types=1);

namespace Iskcon\CommunicationApproval;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use RuntimeException;

const CAMPAIGN_SCHEMA_VERSION = 1;
const CAMPAIGN_CHANNELS = ['email', 'whatsapp'];
const CAMPAIGN_INTERESTS = [
    'all',
    'events',
    'newsletter',
    'classes',
    'volunteering',
    'children-youth',
    'bhakti-vriksha',
];

final class CampaignAuthenticationException extends RuntimeException
{
}

final class CampaignValidationException extends RuntimeException
{
}

function base64UrlEncode(string $value): string
{
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

function base64UrlDecode(string $value): string
{
    if ($value === '' || preg_match('/^[A-Za-z0-9_-]+$/', $value) !== 1) {
        throw new CampaignAuthenticationException('The campaign access handoff is invalid.');
    }
    $decoded = base64_decode(strtr($value, '-_', '+/') . str_repeat('=', (4 - strlen($value) % 4) % 4), true);
    if ($decoded === false) {
        throw new CampaignAuthenticationException('The campaign access handoff is invalid.');
    }

    return $decoded;
}

/** @param array<string, mixed> $claims */
function signCampaignClaims(array $claims, string $key): string
{
    if (strlen($key) < 32) {
        throw new CampaignAuthenticationException('The campaign sign-on key is not configured.');
    }
    try {
        $payload = base64UrlEncode(json_encode($claims, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    } catch (JsonException $error) {
        throw new CampaignAuthenticationException('The campaign handoff could not be encoded.', 0, $error);
    }

    return $payload . '.' . base64UrlEncode(hash_hmac('sha256', $payload, $key, true));
}

/**
 * @return array<string, mixed>
 */
function verifyCampaignClaims(
    string $assertion,
    string $key,
    string $issuer,
    string $audience,
    string $scope,
    int $maximumLifetime,
    ?int $now = null
): array {
    if (strlen($key) < 32 || substr_count($assertion, '.') !== 1) {
        throw new CampaignAuthenticationException('The campaign access handoff is invalid.');
    }
    [$payload, $providedSignature] = explode('.', $assertion, 2);
    $expectedSignature = base64UrlEncode(hash_hmac('sha256', $payload, $key, true));
    if (!hash_equals($expectedSignature, $providedSignature)) {
        throw new CampaignAuthenticationException('The campaign access handoff is invalid.');
    }
    try {
        $claims = json_decode(base64UrlDecode($payload), true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException $error) {
        throw new CampaignAuthenticationException('The campaign access handoff is invalid.', 0, $error);
    }
    if (!is_array($claims)) {
        throw new CampaignAuthenticationException('The campaign access handoff is invalid.');
    }
    $timestamp = $now ?? time();
    $issuedAt = filter_var($claims['iat'] ?? null, FILTER_VALIDATE_INT);
    $expiresAt = filter_var($claims['exp'] ?? null, FILTER_VALIDATE_INT);
    $userId = filter_var($claims['sub'] ?? null, FILTER_VALIDATE_INT);
    $nonce = (string) ($claims['jti'] ?? '');
    if (
        filter_var($claims['v'] ?? null, FILTER_VALIDATE_INT) !== CAMPAIGN_SCHEMA_VERSION
        || ($claims['iss'] ?? '') !== $issuer
        || ($claims['aud'] ?? '') !== $audience
        || ($claims['scope'] ?? '') !== $scope
        || !is_int($issuedAt)
        || !is_int($expiresAt)
        || !is_int($userId)
        || $userId < 1
        || $issuedAt > $timestamp + 30
        || $expiresAt < $timestamp
        || $expiresAt <= $issuedAt
        || $expiresAt - $issuedAt > $maximumLifetime
        || preg_match('/^[a-f0-9]{32}$/', $nonce) !== 1
    ) {
        throw new CampaignAuthenticationException('The campaign access handoff is invalid or expired.');
    }

    return $claims;
}

function uuidV4(): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    $hex = bin2hex($bytes);

    return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
        . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
}

function cleanCampaignText(mixed $value, int $maximumLength, bool $preserveLines = false): string
{
    $text = is_scalar($value) ? strip_tags((string) $value) : '';
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $pattern = $preserveLines ? '/[\t ]+/u' : '/\s+/u';
    $text = trim((string) preg_replace($pattern, ' ', $text));
    if ($preserveLines) {
        $text = trim((string) preg_replace('/\n{3,}/', "\n\n", $text));
    }

    return mb_substr($text, 0, $maximumLength);
}

/** @return array<string, mixed> */
function normalizeDraftClaims(array $claims): array
{
    $campaignId = strtolower((string) ($claims['campaignId'] ?? ''));
    $creatorId = filter_var($claims['sub'] ?? null, FILTER_VALIDATE_INT);
    $recipientCount = filter_var($claims['recipientCount'] ?? null, FILTER_VALIDATE_INT);
    $channel = strtolower((string) ($claims['channel'] ?? ''));
    $interest = strtolower((string) ($claims['interest'] ?? ''));
    $title = cleanCampaignText($claims['title'] ?? '', 160);
    $message = cleanCampaignText($claims['message'] ?? '', 4000, true);
    $fingerprint = strtolower((string) ($claims['audienceFingerprint'] ?? ''));
    $roles = is_array($claims['roles'] ?? null) ? array_values(array_map('strval', $claims['roles'])) : [];
    if (
        preg_match('/^[a-f0-9-]{36}$/', $campaignId) !== 1
        || !is_int($creatorId)
        || $creatorId < 1
        || !is_int($recipientCount)
        || $recipientCount < 1
        || $recipientCount > 1_000_000
        || !in_array($channel, CAMPAIGN_CHANNELS, true)
        || !in_array($interest, CAMPAIGN_INTERESTS, true)
        || $title === ''
        || $message === ''
        || preg_match('/^[a-f0-9]{64}$/', $fingerprint) !== 1
        || !in_array('coordinator', $roles, true)
    ) {
        throw new CampaignValidationException('The campaign draft is incomplete or invalid.');
    }

    return [
        'id' => $campaignId,
        'creatorId' => $creatorId,
        'channel' => $channel,
        'interest' => $interest,
        'title' => $title,
        'message' => $message,
        'recipientCount' => $recipientCount,
        'audienceFingerprint' => $fingerprint,
    ];
}

/** @param array<string, mixed> $campaign */
function createApprovedExportClaims(array $campaign, int $userId, string $key, ?int $now = null): string
{
    if (
        ($campaign['status'] ?? '') !== 'approved'
        || (int) ($campaign['creatorId'] ?? 0) !== $userId
        || (int) ($campaign['approverId'] ?? 0) < 1
        || (int) ($campaign['approverId'] ?? 0) === $userId
        || preg_match('/^[a-f0-9-]{36}$/', (string) ($campaign['approvalEventId'] ?? '')) !== 1
    ) {
        throw new CampaignValidationException('Only the campaign creator can export an approved audience.');
    }
    $issuedAt = $now ?? time();

    return signCampaignClaims([
        'v' => CAMPAIGN_SCHEMA_VERSION,
        'iss' => 'iskcon-communication-campaigns',
        'aud' => 'iskcon-round-rock-crm-campaign-export',
        'scope' => 'approved-export',
        'sub' => (string) $userId,
        'iat' => $issuedAt,
        'exp' => $issuedAt + 120,
        'jti' => bin2hex(random_bytes(16)),
        'campaignId' => $campaign['id'],
        'channel' => $campaign['channel'],
        'interest' => $campaign['interest'],
        'recipientCount' => $campaign['recipientCount'],
        'audienceFingerprint' => $campaign['audienceFingerprint'],
        'approverId' => $campaign['approverId'],
        'approvalEventId' => $campaign['approvalEventId'],
        'titleHash' => hash('sha256', (string) $campaign['title']),
        'messageHash' => hash('sha256', (string) $campaign['message']),
    ], $key);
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
        if ($handle === false || !flock($handle, LOCK_EX)) {
            throw new RuntimeException('Unable to lock the private campaign nonce store.');
        }
        try {
            $contents = stream_get_contents($handle);
            $state = $contents === '' ? [] : json_decode($contents, true, 32, JSON_THROW_ON_ERROR);
            $state = is_array($state) ? $state : [];
            $timestamp = $now ?? time();
            foreach ($state as $key => $expiry) {
                if (!is_int($expiry) || $expiry < $timestamp) {
                    unset($state[$key]);
                }
            }
            $nonceKey = hash('sha256', $nonce);
            $alreadyConsumed = array_key_exists($nonceKey, $state);
            if (!$alreadyConsumed) {
                $state[$nonceKey] = $expiresAt;
            }
            rewind($handle);
            ftruncate($handle, 0);
            $encoded = json_encode($state, JSON_THROW_ON_ERROR);
            if (fwrite($handle, $encoded) !== strlen($encoded) || !fflush($handle)) {
                throw new RuntimeException('Unable to update the private campaign nonce store.');
            }
            flock($handle, LOCK_UN);
        } catch (JsonException $error) {
            throw new RuntimeException('The private campaign nonce store contains invalid JSON.', 0, $error);
        } finally {
            fclose($handle);
        }
        chmod($this->path, 0600);

        return !$alreadyConsumed;
    }

    private function prepareDirectory(): void
    {
        $directory = dirname($this->path);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create the private campaign directory.');
        }
        chmod($directory, 0700);
    }
}

final class JsonlCampaignStore
{
    public function __construct(private readonly string $path)
    {
    }

    /** @param array<string, mixed> $claims
     *  @return array<string, mixed>
     */
    public function createDraft(array $claims, ?DateTimeImmutable $now = null): array
    {
        $draft = normalizeDraftClaims($claims);
        return $this->mutate(function (array $campaigns) use ($draft, $now): array {
            if (isset($campaigns[$draft['id']])) {
                throw new CampaignValidationException('This campaign draft was already imported.');
            }
            return $this->event(
                (string) $draft['id'],
                'draft.created',
                (int) $draft['creatorId'],
                $draft,
                $now
            );
        });
    }

    /** @return array<string, mixed> */
    public function submit(string $campaignId, int $actorId, ?DateTimeImmutable $now = null): array
    {
        return $this->mutate(function (array $campaigns) use ($campaignId, $actorId, $now): array {
            $campaign = $this->requiredCampaign($campaigns, $campaignId);
            if (($campaign['status'] ?? '') !== 'draft' || (int) $campaign['creatorId'] !== $actorId) {
                throw new CampaignValidationException('Only the creator can submit a current draft.');
            }
            return $this->event($campaignId, 'draft.submitted', $actorId, [], $now);
        });
    }

    /** @return array<string, mixed> */
    public function decide(
        string $campaignId,
        string $decision,
        string $note,
        int $actorId,
        ?DateTimeImmutable $now = null
    ): array {
        return $this->mutate(function (array $campaigns) use ($campaignId, $decision, $note, $actorId, $now): array {
            $campaign = $this->requiredCampaign($campaigns, $campaignId);
            if (($campaign['status'] ?? '') !== 'submitted') {
                throw new CampaignValidationException('Only a submitted campaign can be approved or rejected.');
            }
            if ((int) $campaign['creatorId'] === $actorId) {
                throw new CampaignValidationException('A campaign creator cannot approve or reject their own campaign.');
            }
            if (!in_array($decision, ['approved', 'rejected'], true)) {
                throw new CampaignValidationException('Select approve or reject.');
            }
            return $this->event(
                $campaignId,
                'campaign.' . $decision,
                $actorId,
                ['note' => cleanCampaignText($note, 500)],
                $now
            );
        });
    }

    /** @return array<string, array<string, mixed>> */
    public function all(): array
    {
        if (!is_file($this->path)) {
            return [];
        }
        $handle = fopen($this->path, 'rb');
        if ($handle === false || !flock($handle, LOCK_SH)) {
            throw new RuntimeException('Unable to read the private campaign audit log.');
        }
        try {
            $campaigns = $this->reduce($this->readRecords($handle));
            flock($handle, LOCK_UN);
            return $campaigns;
        } finally {
            fclose($handle);
        }
    }

    /** @return array<string, mixed> */
    public function find(string $campaignId): array
    {
        return $this->requiredCampaign($this->all(), $campaignId);
    }

    /** @param callable(array<string, array<string, mixed>>): array<string, mixed> $factory
     *  @return array<string, mixed>
     */
    private function mutate(callable $factory): array
    {
        $this->prepareDirectory();
        $handle = fopen($this->path, 'c+b');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            throw new RuntimeException('Unable to lock the private campaign audit log.');
        }
        try {
            $campaigns = $this->reduce($this->readRecords($handle));
            $event = $factory($campaigns);
            fseek($handle, 0, SEEK_END);
            $line = json_encode($event, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
            if (fwrite($handle, $line) !== strlen($line) || !fflush($handle)) {
                throw new RuntimeException('Unable to save the campaign audit event.');
            }
            flock($handle, LOCK_UN);
        } catch (JsonException $error) {
            throw new RuntimeException('The private campaign audit log contains invalid JSON.', 0, $error);
        } finally {
            fclose($handle);
        }
        chmod($this->path, 0600);

        return $event;
    }

    /** @return array<int, array<string, mixed>> */
    private function readRecords($handle): array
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

    /** @param array<int, array<string, mixed>> $events
     *  @return array<string, array<string, mixed>>
     */
    private function reduce(array $events): array
    {
        $campaigns = [];
        foreach ($events as $event) {
            $id = strtolower((string) ($event['campaignId'] ?? ''));
            $type = (string) ($event['type'] ?? '');
            $data = is_array($event['data'] ?? null) ? $event['data'] : [];
            if ($type === 'draft.created') {
                $campaigns[$id] = [
                    ...$data,
                    'id' => $id,
                    'status' => 'draft',
                    'createdAt' => (string) ($event['occurredAt'] ?? ''),
                    'createdEventId' => (string) ($event['eventId'] ?? ''),
                    'submittedAt' => null,
                    'approverId' => null,
                    'decisionNote' => '',
                    'decidedAt' => null,
                    'approvalEventId' => null,
                ];
            } elseif (isset($campaigns[$id]) && $type === 'draft.submitted') {
                $campaigns[$id]['status'] = 'submitted';
                $campaigns[$id]['submittedAt'] = (string) ($event['occurredAt'] ?? '');
            } elseif (isset($campaigns[$id]) && in_array($type, ['campaign.approved', 'campaign.rejected'], true)) {
                $campaigns[$id]['status'] = substr($type, strlen('campaign.'));
                $campaigns[$id]['approverId'] = (int) ($event['actorId'] ?? 0);
                $campaigns[$id]['decisionNote'] = (string) ($data['note'] ?? '');
                $campaigns[$id]['decidedAt'] = (string) ($event['occurredAt'] ?? '');
                $campaigns[$id]['approvalEventId'] = (string) ($event['eventId'] ?? '');
            }
        }
        return $campaigns;
    }

    /** @param array<string, array<string, mixed>> $campaigns
     *  @return array<string, mixed>
     */
    private function requiredCampaign(array $campaigns, string $campaignId): array
    {
        $campaignId = strtolower($campaignId);
        if (preg_match('/^[a-f0-9-]{36}$/', $campaignId) !== 1 || !isset($campaigns[$campaignId])) {
            throw new CampaignValidationException('The selected campaign does not exist.');
        }
        return $campaigns[$campaignId];
    }

    /** @param array<string, mixed> $data
     *  @return array<string, mixed>
     */
    private function event(
        string $campaignId,
        string $type,
        int $actorId,
        array $data,
        ?DateTimeImmutable $now
    ): array {
        $occurredAt = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('UTC'));
        return [
            'schemaVersion' => CAMPAIGN_SCHEMA_VERSION,
            'eventId' => uuidV4(),
            'campaignId' => strtolower($campaignId),
            'type' => $type,
            'occurredAt' => $occurredAt->format(DATE_ATOM),
            'actorId' => $actorId,
            'data' => $data,
        ];
    }

    private function prepareDirectory(): void
    {
        $directory = dirname($this->path);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create the private campaign directory.');
        }
        chmod($directory, 0700);
    }
}
