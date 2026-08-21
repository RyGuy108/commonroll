<?php

declare(strict_types=1);

namespace Iskcon\WebsiteIntegration;

/**
 * @return string[]
 */
function normalizeWebsiteOrigins(string $value, bool $httpsOnly = false): array
{
    $origins = [];
    foreach (explode(',', $value) as $candidate) {
        $origin = normalizeWebsiteOrigin($candidate, $httpsOnly);
        if ($origin !== null) {
            $origins[$origin] = true;
        }
    }

    return array_keys($origins);
}

function normalizeWebsiteOrigin(string $value, bool $httpsOnly = false): ?string
{
    $value = trim($value);
    if ($value === '' || preg_match('/[\x00-\x20\x7f]/', $value) === 1) {
        return null;
    }
    $parts = parse_url($value);
    if (
        !is_array($parts)
        || !isset($parts['scheme'], $parts['host'])
        || isset($parts['user'])
        || isset($parts['pass'])
        || isset($parts['query'])
        || isset($parts['fragment'])
        || !in_array($parts['path'] ?? '', ['', '/'], true)
    ) {
        return null;
    }
    $scheme = strtolower((string) $parts['scheme']);
    $host = strtolower(rtrim((string) $parts['host'], '.'));
    if (
        !in_array($scheme, ['http', 'https'], true)
        || ($httpsOnly && $scheme !== 'https')
        || $host === ''
        || preg_match('/^[a-z0-9.-]+$/', $host) !== 1
    ) {
        return null;
    }
    $port = isset($parts['port']) ? (int) $parts['port'] : null;
    if ($port !== null && ($port < 1 || $port > 65535)) {
        return null;
    }
    $defaultPort = ($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80);

    return $scheme . '://' . $host . ($port !== null && !$defaultPort ? ':' . $port : '');
}

/**
 * @param array<string, mixed> $server
 */
function currentWebsiteOrigin(array $server): ?string
{
    $host = trim((string) ($server['HTTP_HOST'] ?? ''));
    if ($host === '' || preg_match('/^[a-z0-9.-]+(?::[0-9]{1,5})?$/i', $host) !== 1) {
        return null;
    }
    $forwarded = strtolower(trim(explode(',', (string) ($server['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
    $scheme = in_array($forwarded, ['http', 'https'], true)
        ? $forwarded
        : (!empty($server['HTTPS']) && $server['HTTPS'] !== 'off' ? 'https' : 'http');

    return normalizeWebsiteOrigin($scheme . '://' . $host);
}

/**
 * @param string[] $origins
 * @param array<string, mixed> $server
 * @return string[]
 */
function withCurrentWebsiteOrigin(array $origins, array $server): array
{
    $current = currentWebsiteOrigin($server);
    if ($current !== null) {
        $origins[] = $current;
    }

    return array_values(array_unique($origins));
}

/**
 * @param string[] $allowedOrigins
 */
function approvedWebsiteSourcePage(mixed $candidate, array $allowedOrigins, string $fallback): string
{
    if (!is_scalar($candidate) && $candidate !== null) {
        return $fallback;
    }
    $value = trim((string) $candidate);
    if ($value === '' || strlen($value) > 255 || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
        return $fallback;
    }
    $parts = parse_url($value);
    if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
        return $fallback;
    }
    $originValue = strtolower((string) $parts['scheme']) . '://' . strtolower((string) $parts['host']);
    if (isset($parts['port'])) {
        $originValue .= ':' . (int) $parts['port'];
    }
    $origin = normalizeWebsiteOrigin($originValue);
    if ($origin === null || !in_array($origin, $allowedOrigins, true)) {
        return $fallback;
    }
    $path = isset($parts['path']) && $parts['path'] !== '' ? (string) $parts['path'] : '/';
    $query = isset($parts['query']) && $parts['query'] !== '' ? '?' . (string) $parts['query'] : '';

    return substr($origin . $path . $query, 0, 255);
}

/**
 * @param array<string, mixed> $query
 */
function isWebsiteEmbedRequest(array $query): bool
{
    return strtolower(trim((string) ($query['embed'] ?? ''))) === 'wix';
}

/**
 * @param string[] $origins
 */
function websiteFrameAncestorsPolicy(array $origins): string
{
    $safe = [];
    foreach ($origins as $origin) {
        $normalized = normalizeWebsiteOrigin($origin);
        if ($normalized !== null) {
            $safe[] = $normalized;
        }
    }
    if ($safe === []) {
        return "'none'";
    }

    return "'self' " . implode(' ', array_values(array_unique($safe)));
}
