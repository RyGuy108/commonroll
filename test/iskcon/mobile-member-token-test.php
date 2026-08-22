#!/usr/bin/env php
<?php

declare(strict_types=1);

use ChurchCRM\Plugins\IskconTempleOperations\MobileMemberAuthenticationException;
use ChurchCRM\Plugins\IskconTempleOperations\MobileMemberConfigurationException;
use ChurchCRM\Plugins\IskconTempleOperations\MobileMemberTokenVerifier;

require dirname(__DIR__, 2) . '/integrations/churchcrm-plugins/iskcon-temple-operations/src/MobileMemberTokenVerifier.php';

function mobileMemberAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function mobileMemberBase64Url(string $value): string
{
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

/** @param array<string, mixed> $claims */
function mobileMemberToken(array $claims, OpenSSLAsymmetricKey $privateKey, array $header = []): string
{
    $header += ['alg' => 'RS256', 'typ' => 'at+jwt', 'kid' => 'fixture-2026'];
    $encodedHeader = mobileMemberBase64Url(json_encode($header, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    $encodedClaims = mobileMemberBase64Url(json_encode($claims, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    $signingInput = $encodedHeader . '.' . $encodedClaims;
    $signature = '';
    if (!openssl_sign($signingInput, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
        throw new RuntimeException('Could not sign the member API fixture token.');
    }
    return $signingInput . '.' . mobileMemberBase64Url($signature);
}

$temporaryDirectory = sys_get_temp_dir() . '/iskcon-member-token-' . bin2hex(random_bytes(5));
mkdir($temporaryDirectory, 0700);
$publicKeyPath = $temporaryDirectory . '/member-api-public.pem';
$privateKey = openssl_pkey_new([
    'private_key_type' => OPENSSL_KEYTYPE_RSA,
    'private_key_bits' => 2048,
]);
if (!$privateKey instanceof OpenSSLAsymmetricKey) {
    throw new RuntimeException('Could not create the member API test key.');
}
$details = openssl_pkey_get_details($privateKey);
if (!is_array($details) || !is_string($details['key'] ?? null)) {
    throw new RuntimeException('Could not export the member API test public key.');
}
file_put_contents($publicKeyPath, $details['key']);
chmod($publicKeyPath, 0600);

$now = 1787335200;
$baseClaims = [
    'iss' => 'https://identity.roundrockiskcon.com',
    'aud' => 'iskcon-round-rock-member',
    'sub' => 'oidc|member-77',
    'crm_person_id' => 77,
    'name' => 'Test Member',
    'email' => 'MEMBER@example.org',
    'scope' => 'openid temple:member',
    'iat' => $now,
    'nbf' => $now,
    'exp' => $now + 600,
    'jti' => 'mobile-member-fixture-token-0001',
];

try {
    $verifier = new MobileMemberTokenVerifier(
        'https://identity.roundrockiskcon.com',
        'iskcon-round-rock-member',
        $publicKeyPath,
        'fixture-2026',
        'production'
    );
    mobileMemberAssert($verifier->isConfigured(), 'A safe member token verifier was not configured.');
    $identity = $verifier->verifyAuthorizationHeader(
        'Bearer ' . mobileMemberToken($baseClaims, $privateKey),
        $now + 30
    );
    mobileMemberAssert($identity['sub'] === '77', 'The immutable CRM person ID did not become the API subject.');
    mobileMemberAssert($identity['oidcSub'] === 'oidc|member-77', 'The identity-provider subject was lost.');
    mobileMemberAssert($identity['email'] === 'member@example.org', 'Member email normalization failed.');
    mobileMemberAssert($identity['roles'] === ['member'], 'A mobile token gained staff roles.');

    foreach ([
        'wrong audience' => array_replace($baseClaims, ['aud' => 'other-api']),
        'missing scope' => array_replace($baseClaims, ['scope' => 'openid profile']),
        'expired token' => array_replace($baseClaims, ['iat' => $now - 1200, 'nbf' => $now - 1200, 'exp' => $now - 120]),
        'excessive lifetime' => array_replace($baseClaims, ['exp' => $now + 901]),
        'missing CRM mapping' => array_diff_key($baseClaims, ['crm_person_id' => true]),
    ] as $label => $claims) {
        try {
            $verifier->verifyAuthorizationHeader('Bearer ' . mobileMemberToken($claims, $privateKey), $now);
            throw new RuntimeException("The verifier accepted a token with {$label}.");
        } catch (MobileMemberAuthenticationException) {
        }
    }

    try {
        $verifier->verifyAuthorizationHeader(
            'Bearer ' . mobileMemberToken($baseClaims, $privateKey, ['alg' => 'HS256']),
            $now
        );
        throw new RuntimeException('The verifier accepted a non-RS256 token.');
    } catch (MobileMemberAuthenticationException) {
    }

    $disabled = new MobileMemberTokenVerifier('', '', '', '', 'production');
    try {
        $disabled->verifyAuthorizationHeader('Bearer invalid', $now);
        throw new RuntimeException('An unconfigured member API accepted authentication.');
    } catch (MobileMemberConfigurationException) {
    }

    echo "ISKCON mobile member token tests passed.\n";
} finally {
    @unlink($publicKeyPath);
    @rmdir($temporaryDirectory);
}
