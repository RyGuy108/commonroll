<?php

declare(strict_types=1);

namespace ChurchCRM\Plugins\IskconCommunications;

use JsonException;
use RuntimeException;

final class CampaignApproval
{
    /** @param array<string, mixed> $claims */
    public static function sign(array $claims, string $key): string
    {
        if (strlen($key) < 32) {
            throw new RuntimeException('The campaign approval key is not configured.');
        }

        try {
            $payload = self::base64UrlEncode(json_encode($claims, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        } catch (JsonException $error) {
            throw new RuntimeException('The campaign handoff could not be encoded.', 0, $error);
        }
        $signature = self::base64UrlEncode(hash_hmac('sha256', $payload, $key, true));

        return $payload . '.' . $signature;
    }

    /** @return array<string, mixed> */
    public static function verify(string $assertion, string $key): array
    {
        if (strlen($key) < 32 || substr_count($assertion, '.') !== 1) {
            throw new RuntimeException('The campaign approval handoff is invalid.');
        }
        [$payload, $providedSignature] = explode('.', $assertion, 2);
        $expectedSignature = self::base64UrlEncode(hash_hmac('sha256', $payload, $key, true));
        if (!hash_equals($expectedSignature, $providedSignature)) {
            throw new RuntimeException('The campaign approval handoff is invalid.');
        }

        try {
            $claims = json_decode(self::base64UrlDecode($payload), true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new RuntimeException('The campaign approval handoff is invalid.', 0, $error);
        }
        if (!is_array($claims)) {
            throw new RuntimeException('The campaign approval handoff is invalid.');
        }

        return $claims;
    }

    /**
     * @param array<int, array{personIds: int[], contact: string}> $recipients
     */
    public static function audienceFingerprint(array $recipients): string
    {
        $canonical = [];
        foreach ($recipients as $recipient) {
            $personIds = array_map('intval', $recipient['personIds'] ?? []);
            sort($personIds, SORT_NUMERIC);
            $canonical[] = [
                'contact' => (string) ($recipient['contact'] ?? ''),
                'personIds' => array_values($personIds),
            ];
        }
        usort($canonical, static fn (array $left, array $right): int => strcmp($left['contact'], $right['contact']));

        try {
            return hash('sha256', json_encode($canonical, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        } catch (JsonException $error) {
            throw new RuntimeException('The communication audience could not be fingerprinted.', 0, $error);
        }
    }

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $value): string
    {
        if ($value === '' || preg_match('/^[A-Za-z0-9_-]+$/', $value) !== 1) {
            throw new RuntimeException('The campaign approval handoff is invalid.');
        }
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';
        $decoded = '';
        $buffer = 0;
        $bits = 0;
        for ($index = 0, $length = strlen($value); $index < $length; $index++) {
            $digit = strpos($alphabet, $value[$index]);
            if ($digit === false) {
                throw new RuntimeException('The campaign approval handoff is invalid.');
            }
            $buffer = ($buffer << 6) | $digit;
            $bits += 6;
            if ($bits >= 8) {
                $bits -= 8;
                $decoded .= chr(($buffer >> $bits) & 0xff);
                $buffer &= (1 << $bits) - 1;
            }
        }
        if ($bits > 0 && $buffer !== 0) {
            throw new RuntimeException('The campaign approval handoff is invalid.');
        }

        return $decoded;
    }
}
