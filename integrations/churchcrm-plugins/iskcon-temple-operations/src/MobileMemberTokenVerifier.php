<?php

declare(strict_types=1);

namespace ChurchCRM\Plugins\IskconTempleOperations;

use JsonException;
use RuntimeException;

final class MobileMemberConfigurationException extends RuntimeException
{
}

final class MobileMemberAuthenticationException extends RuntimeException
{
}

/**
 * Verifies short-lived RS256 access tokens issued for the member app.
 *
 * The app is a public OAuth client and never receives a client secret. The
 * configured identity provider must add the immutable CRM person ID only after
 * an administrator has completed the account mapping.
 */
final class MobileMemberTokenVerifier
{
    private const REQUIRED_SCOPE = 'temple:member';
    private const MAX_TOKEN_BYTES = 8192;
    private const MAX_TOKEN_LIFETIME_SECONDS = 900;
    private const CLOCK_SKEW_SECONDS = 60;

    public function __construct(
        private readonly string $issuer,
        private readonly string $audience,
        private readonly string $publicKeyPath,
        private readonly string $keyId = '',
        private readonly string $environment = 'production'
    ) {
    }

    public function configurationError(): ?string
    {
        if (!$this->validIssuer()) {
            return 'The member token issuer is not configured safely.';
        }
        if ($this->audience === '' || strlen($this->audience) > 240) {
            return 'The member token audience is not configured.';
        }
        if ($this->publicKeyPath === '' || !str_starts_with($this->publicKeyPath, '/')) {
            return 'The member token public-key path is not configured.';
        }
        if (is_link($this->publicKeyPath) || !is_file($this->publicKeyPath) || !is_readable($this->publicKeyPath)) {
            return 'The member token public key is unavailable.';
        }
        $size = filesize($this->publicKeyPath);
        if (!is_int($size) || $size < 256 || $size > 65536) {
            return 'The member token public key has an invalid size.';
        }
        $pem = file_get_contents($this->publicKeyPath);
        $publicKey = is_string($pem) ? openssl_pkey_get_public($pem) : false;
        $details = $publicKey === false ? false : openssl_pkey_get_details($publicKey);
        if (!is_array($details)
            || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA
            || (int) ($details['bits'] ?? 0) < 2048
        ) {
            return 'The member token public key must be an RSA key with at least 2,048 bits.';
        }
        if ($this->keyId !== '' && preg_match('/^[A-Za-z0-9._:-]{1,160}$/', $this->keyId) !== 1) {
            return 'The member token key ID is invalid.';
        }
        return null;
    }

    public function isConfigured(): bool
    {
        return $this->configurationError() === null;
    }

    /** @return array<string, mixed> */
    public function verifyAuthorizationHeader(string $authorization, ?int $now = null): array
    {
        $configurationError = $this->configurationError();
        if ($configurationError !== null) {
            throw new MobileMemberConfigurationException($configurationError);
        }
        if (strlen($authorization) > self::MAX_TOKEN_BYTES + 16
            || preg_match('/^Bearer ([A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+)$/D', $authorization, $matches) !== 1
        ) {
            throw new MobileMemberAuthenticationException('A valid member access token is required.');
        }
        $token = $matches[1];
        if (strlen($token) > self::MAX_TOKEN_BYTES) {
            throw new MobileMemberAuthenticationException('The member access token is invalid.');
        }
        [$headerPart, $claimsPart, $signaturePart] = explode('.', $token);
        $header = $this->decodeJsonPart($headerPart);
        $claims = $this->decodeJsonPart($claimsPart);
        $signature = $this->decodeBase64Url($signaturePart);

        if (($header['alg'] ?? '') !== 'RS256') {
            throw new MobileMemberAuthenticationException('The member access token algorithm is not allowed.');
        }
        $type = (string) ($header['typ'] ?? 'JWT');
        if (!in_array($type, ['JWT', 'at+jwt'], true)) {
            throw new MobileMemberAuthenticationException('The member access token type is invalid.');
        }
        if ($this->keyId !== '' && !hash_equals($this->keyId, (string) ($header['kid'] ?? ''))) {
            throw new MobileMemberAuthenticationException('The member access token key is not trusted.');
        }

        $pem = file_get_contents($this->publicKeyPath);
        $publicKey = is_string($pem) ? openssl_pkey_get_public($pem) : false;
        if ($publicKey === false) {
            throw new MobileMemberConfigurationException('The member token public key could not be loaded.');
        }
        $verification = openssl_verify(
            $headerPart . '.' . $claimsPart,
            $signature,
            $publicKey,
            OPENSSL_ALGO_SHA256
        );
        if ($verification !== 1) {
            throw new MobileMemberAuthenticationException('The member access token signature is invalid.');
        }

        $instant = $now ?? time();
        $issuedAt = $this->integerClaim($claims, 'iat');
        $expiresAt = $this->integerClaim($claims, 'exp');
        $notBefore = isset($claims['nbf']) ? $this->integerClaim($claims, 'nbf') : $issuedAt;
        if ($issuedAt > $instant + self::CLOCK_SKEW_SECONDS
            || $notBefore > $instant + self::CLOCK_SKEW_SECONDS
            || $expiresAt <= $instant - self::CLOCK_SKEW_SECONDS
            || $expiresAt <= $issuedAt
            || $expiresAt - $issuedAt > self::MAX_TOKEN_LIFETIME_SECONDS
        ) {
            throw new MobileMemberAuthenticationException('The member access token is expired or outside its allowed lifetime.');
        }
        if (!hash_equals($this->issuer, (string) ($claims['iss'] ?? '')) || !$this->audienceMatches($claims['aud'] ?? null)) {
            throw new MobileMemberAuthenticationException('The member access token issuer or audience is invalid.');
        }
        $scopes = preg_split('/\s+/', trim((string) ($claims['scope'] ?? ''))) ?: [];
        if (!in_array(self::REQUIRED_SCOPE, $scopes, true)) {
            throw new MobileMemberAuthenticationException('The member access token does not grant member access.');
        }

        $subject = trim((string) ($claims['sub'] ?? ''));
        $jti = trim((string) ($claims['jti'] ?? ''));
        $personId = filter_var($claims['crm_person_id'] ?? null, FILTER_VALIDATE_INT);
        $email = strtolower(trim((string) ($claims['email'] ?? '')));
        $name = trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) ($claims['name'] ?? ''))));
        if ($subject === '' || strlen($subject) > 240
            || preg_match('/^[A-Za-z0-9._:-]{8,200}$/', $jti) !== 1
            || !is_int($personId) || $personId < 1
            || filter_var($email, FILTER_VALIDATE_EMAIL) === false
            || $name === '' || mb_strlen($name) > 120
        ) {
            throw new MobileMemberAuthenticationException('The member access token identity is incomplete.');
        }

        return [
            'sub' => (string) $personId,
            'oidcSub' => $subject,
            'name' => $name,
            'email' => $email,
            'roles' => ['member'],
            'jti' => $jti,
            'expiresAt' => $expiresAt,
        ];
    }

    private function validIssuer(): bool
    {
        if ($this->issuer === '' || filter_var($this->issuer, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $parts = parse_url($this->issuer);
        if (!is_array($parts) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return false;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($scheme === 'https' && $host !== '') {
            return true;
        }
        return $this->environment !== 'production'
            && $scheme === 'http'
            && ($host === 'localhost' || $host === '127.0.0.1' || str_ends_with($host, '.ddev.site'));
    }

    /** @return array<string, mixed> */
    private function decodeJsonPart(string $part): array
    {
        try {
            $decoded = json_decode($this->decodeBase64Url($part), true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new MobileMemberAuthenticationException('The member access token is malformed.');
        }
        if (!is_array($decoded)) {
            throw new MobileMemberAuthenticationException('The member access token is malformed.');
        }
        return $decoded;
    }

    private function decodeBase64Url(string $value): string
    {
        if ($value === '' || preg_match('/^[A-Za-z0-9_-]+$/D', $value) !== 1) {
            throw new MobileMemberAuthenticationException('The member access token is malformed.');
        }
        $padding = (4 - strlen($value) % 4) % 4;
        $decoded = base64_decode(strtr($value, '-_', '+/') . str_repeat('=', $padding), true);
        if ($decoded === false) {
            throw new MobileMemberAuthenticationException('The member access token is malformed.');
        }
        return $decoded;
    }

    /** @param array<string, mixed> $claims */
    private function integerClaim(array $claims, string $name): int
    {
        $value = $claims[$name] ?? null;
        if (!is_int($value)) {
            throw new MobileMemberAuthenticationException('The member access token time claims are invalid.');
        }
        return $value;
    }

    private function audienceMatches(mixed $audience): bool
    {
        if (is_string($audience)) {
            return hash_equals($this->audience, $audience);
        }
        if (!is_array($audience)) {
            return false;
        }
        foreach ($audience as $candidate) {
            if (is_string($candidate) && hash_equals($this->audience, $candidate)) {
                return true;
            }
        }
        return false;
    }
}
