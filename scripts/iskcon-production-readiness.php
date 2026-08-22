#!/usr/bin/env php
<?php

declare(strict_types=1);

/** @return array<string, string> */
function parseProductionEnvFile(string $path): array
{
    if (!is_file($path) || !is_readable($path)) {
        throw new RuntimeException('The production environment file is not readable.');
    }
    $values = [];
    foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $lineNumber => $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        if (preg_match('/^([A-Z][A-Z0-9_]*)=(.*)$/', $line, $matches) !== 1) {
            throw new RuntimeException('Invalid environment entry on line ' . ($lineNumber + 1) . '.');
        }
        $key = $matches[1];
        if (array_key_exists($key, $values)) {
            throw new RuntimeException("Duplicate environment entry: {$key}.");
        }
        $value = trim($matches[2]);
        if (strlen($value) >= 2) {
            $first = $value[0];
            $last = $value[strlen($value) - 1];
            if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                $value = substr($value, 1, -1);
            }
        }
        $values[$key] = $value;
    }

    return $values;
}

/** @return int[] */
function productionUserIds(string $value, string $label, array &$errors): array
{
    $ids = [];
    foreach (explode(',', $value) as $candidate) {
        $candidate = trim($candidate);
        if (preg_match('/^[1-9][0-9]*$/', $candidate) !== 1) {
            $errors[] = "{$label} must contain only comma-separated positive user IDs.";
            return [];
        }
        $ids[(int) $candidate] = true;
    }
    if (count($ids) < 2) {
        $errors[] = "{$label} must include a primary and backup nominee.";
    }

    return array_keys($ids);
}

function productionDomainIsValid(string $domain): bool
{
    if (
        $domain === ''
        || strlen($domain) > 253
        || filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
    ) {
        return false;
    }
    foreach (['localhost', '.local', '.invalid', '.example', '.example.com', '.example.org', '.example.net', '.ddev.site'] as $blocked) {
        if ($domain === ltrim($blocked, '.') || str_ends_with($domain, $blocked)) {
            return false;
        }
    }

    return true;
}

function productionDirectoryIsSafe(string $path): bool
{
    if (!str_starts_with($path, '/') || str_contains($path, "\0")) {
        return false;
    }
    $normalized = rtrim(preg_replace('#/+#', '/', $path) ?? '', '/');
    if ($normalized === '') {
        $normalized = '/';
    }

    return !in_array($normalized, ['/', '/etc', '/home', '/srv', '/tmp', '/var', '/var/tmp'], true);
}

function productionSecretFileIsPrivate(string $path): bool
{
    $permissions = fileperms($path);
    return is_int($permissions) && ($permissions & 0077) === 0;
}

/** @param array<string, string> $config
 *  @return string[]
 */
function validateProductionConfiguration(array $config, bool $checkFilesystem = true): array
{
    $errors = [];
    $required = [
        'CRM_DOMAIN',
        'INTAKE_DOMAIN',
        'CAMPAIGN_DOMAIN',
        'OPERATIONS_DOMAIN',
        'ACME_EMAIL',
        'SECRET_DIR',
        'STATE_DIR',
        'BACKUP_DIR',
        'BACKUP_RETENTION_DAYS',
        'BACKUP_AGE_RECIPIENT',
        'ISKCON_INTAKE_ALLOWED_ORIGINS',
        'ISKCON_INTAKE_EMBED_ORIGINS',
        'ISKCON_OPERATIONS_ALLOWED_ORIGINS',
        'ISKCON_OPERATIONS_EMBED_ORIGINS',
        'ISKCON_ADMIN_USER_IDS',
        'ISKCON_REVIEW_ALLOWED_USER_IDS',
        'ISKCON_COMMUNICATION_ALLOWED_USER_IDS',
        'ISKCON_COMMUNICATION_APPROVER_USER_IDS',
        'ISKCON_OPERATIONS_ADMIN_USER_IDS',
        'ISKCON_OPERATIONS_PROGRAM_USER_IDS',
        'ISKCON_OPERATIONS_VOLUNTEER_USER_IDS',
        'ISKCON_OPERATIONS_CARE_USER_IDS',
        'ISKCON_OPERATIONS_FINANCE_USER_IDS',
        'ISKCON_OPERATIONS_PUBLISHER_USER_IDS',
    ];
    foreach ($required as $key) {
        if (trim($config[$key] ?? '') === '') {
            $errors[] = "Missing required setting: {$key}.";
        }
    }

    $domains = [];
    foreach (['CRM_DOMAIN', 'INTAKE_DOMAIN', 'CAMPAIGN_DOMAIN', 'OPERATIONS_DOMAIN'] as $key) {
        $domain = strtolower(trim($config[$key] ?? ''));
        if (!productionDomainIsValid($domain)) {
            $errors[] = "{$key} must be a real production hostname.";
        }
        $domains[$domain] = ($domains[$domain] ?? 0) + 1;
    }
    if (max($domains ?: [0]) > 1) {
        $errors[] = 'CRM, intake, campaign, and operations services must use four distinct hostnames.';
    }
    if (filter_var($config['ACME_EMAIL'] ?? '', FILTER_VALIDATE_EMAIL) === false) {
        $errors[] = 'ACME_EMAIL must be a valid administrator email address.';
    }

    $ports = [];
    foreach (['CRM_HTTP_PORT' => '8080', 'INTAKE_HTTP_PORT' => '8081', 'CAMPAIGN_HTTP_PORT' => '8082', 'OPERATIONS_HTTP_PORT' => '8083'] as $key => $default) {
        $value = $config[$key] ?? $default;
        if (filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]) === false) {
            $errors[] = "{$key} must be a valid TCP port.";
        }
        $ports[$value] = ($ports[$value] ?? 0) + 1;
    }
    if (max($ports ?: [0]) > 1) {
        $errors[] = 'The four loopback HTTP ports must be distinct.';
    }

    foreach (['SECRET_DIR', 'STATE_DIR', 'BACKUP_DIR'] as $key) {
        if (!productionDirectoryIsSafe(trim($config[$key] ?? ''))) {
            $errors[] = "{$key} must be a narrow absolute path, not a broad system directory.";
        }
    }
    $directoryValues = array_map(
        static fn (string $key): string => rtrim(trim($config[$key] ?? ''), '/'),
        ['SECRET_DIR', 'STATE_DIR', 'BACKUP_DIR']
    );
    if (count(array_unique($directoryValues)) !== count($directoryValues)) {
        $errors[] = 'Secret, state, and backup directories must be separate.';
    }
    foreach ($directoryValues as $index => $directory) {
        foreach ($directoryValues as $otherIndex => $otherDirectory) {
            if ($index !== $otherIndex && $directory !== '' && str_starts_with($otherDirectory . '/', $directory . '/')) {
                $errors[] = 'Secret, state, and backup directories must not be nested inside one another.';
                break 2;
            }
        }
    }

    $retention = filter_var($config['BACKUP_RETENTION_DAYS'] ?? '', FILTER_VALIDATE_INT);
    if (!is_int($retention) || $retention < 7 || $retention > 365) {
        $errors[] = 'BACKUP_RETENTION_DAYS must be between 7 and 365.';
    }
    if (preg_match('/^age1[0-9a-z]{20,}$/', trim($config['BACKUP_AGE_RECIPIENT'] ?? '')) !== 1) {
        $errors[] = 'BACKUP_AGE_RECIPIENT must be a real age public recipient.';
    }

    foreach ([
        'ISKCON_INTAKE_ALLOWED_ORIGINS' => 'intake',
        'ISKCON_INTAKE_EMBED_ORIGINS' => 'intake embed',
        'ISKCON_OPERATIONS_ALLOWED_ORIGINS' => 'operations',
        'ISKCON_OPERATIONS_EMBED_ORIGINS' => 'operations embed',
    ] as $key => $label) {
        $origins = array_values(array_unique(array_filter(array_map(
            'trim',
            explode(',', $config[$key] ?? '')
        ))));
        foreach ($origins as $origin) {
            $parts = parse_url($origin);
            if (
                !is_array($parts)
                || ($parts['scheme'] ?? '') !== 'https'
                || !productionDomainIsValid(strtolower((string) ($parts['host'] ?? '')))
                || isset($parts['user'])
                || isset($parts['pass'])
                || isset($parts['query'])
                || isset($parts['fragment'])
                || !in_array($parts['path'] ?? '', ['', '/'], true)
            ) {
                $errors[] = "Every {$label} origin must be an HTTPS origin with no path, query, or credentials.";
                break;
            }
        }
        if (!in_array('https://www.roundrockiskcon.com', $origins, true)) {
            $errors[] = "The official www.roundrockiskcon.com website origin must be allowed for {$label}.";
        }
    }
    foreach ([
        'ISKCON_INTAKE_EMBED_ORIGINS' => 'ISKCON_INTAKE_ALLOWED_ORIGINS',
        'ISKCON_OPERATIONS_EMBED_ORIGINS' => 'ISKCON_OPERATIONS_ALLOWED_ORIGINS',
    ] as $embedKey => $allowedKey) {
        $embedOrigins = array_values(array_unique(array_filter(array_map(
            'trim',
            explode(',', $config[$embedKey] ?? '')
        ))));
        $allowed = array_values(array_unique(array_filter(array_map(
            'trim',
            explode(',', $config[$allowedKey] ?? '')
        ))));
        if (array_diff($embedOrigins, $allowed) !== []) {
            $errors[] = "{$embedKey} must be a subset of {$allowedKey}.";
        }
    }

    $memberApiKeys = [
        'ISKCON_MEMBER_API_ISSUER',
        'ISKCON_MEMBER_API_AUDIENCE',
        'ISKCON_MEMBER_API_KEY_ID',
        'ISKCON_MEMBER_API_ALLOWED_ORIGINS',
    ];
    $memberApiConfigured = false;
    foreach ($memberApiKeys as $key) {
        if (trim($config[$key] ?? '') !== '') {
            $memberApiConfigured = true;
            break;
        }
    }
    if ($memberApiConfigured) {
        foreach (['ISKCON_MEMBER_API_ISSUER', 'ISKCON_MEMBER_API_AUDIENCE', 'ISKCON_MEMBER_API_ALLOWED_ORIGINS'] as $key) {
            if (trim($config[$key] ?? '') === '') {
                $errors[] = "Member API configuration is incomplete: {$key} is required.";
            }
        }
        $issuer = trim($config['ISKCON_MEMBER_API_ISSUER'] ?? '');
        $issuerParts = parse_url($issuer);
        if (
            !is_array($issuerParts)
            || ($issuerParts['scheme'] ?? '') !== 'https'
            || !productionDomainIsValid(strtolower((string) ($issuerParts['host'] ?? '')))
            || isset($issuerParts['user'])
            || isset($issuerParts['pass'])
            || isset($issuerParts['query'])
            || isset($issuerParts['fragment'])
        ) {
            $errors[] = 'ISKCON_MEMBER_API_ISSUER must be a real HTTPS identity-provider URL.';
        }
        $audience = trim($config['ISKCON_MEMBER_API_AUDIENCE'] ?? '');
        if ($audience !== '' && (strlen($audience) > 240 || preg_match('/\s/', $audience) === 1)) {
            $errors[] = 'ISKCON_MEMBER_API_AUDIENCE must be a single value no longer than 240 characters.';
        }
        $keyId = trim($config['ISKCON_MEMBER_API_KEY_ID'] ?? '');
        if ($keyId !== '' && preg_match('/^[A-Za-z0-9._:-]{1,160}$/', $keyId) !== 1) {
            $errors[] = 'ISKCON_MEMBER_API_KEY_ID contains unsupported characters.';
        }
        $memberOrigins = array_values(array_unique(array_filter(array_map(
            'trim',
            explode(',', $config['ISKCON_MEMBER_API_ALLOWED_ORIGINS'] ?? '')
        ))));
        foreach ($memberOrigins as $origin) {
            $parts = parse_url($origin);
            if (
                !is_array($parts)
                || ($parts['scheme'] ?? '') !== 'https'
                || !productionDomainIsValid(strtolower((string) ($parts['host'] ?? '')))
                || isset($parts['user'])
                || isset($parts['pass'])
                || isset($parts['query'])
                || isset($parts['fragment'])
                || !in_array($parts['path'] ?? '', ['', '/'], true)
            ) {
                $errors[] = 'Every member API origin must be a real HTTPS origin with no path, query, or credentials.';
                break;
            }
        }
    }

    $adminIds = productionUserIds($config['ISKCON_ADMIN_USER_IDS'] ?? '', 'Administrator nominees', $errors);
    $reviewerIds = productionUserIds($config['ISKCON_REVIEW_ALLOWED_USER_IDS'] ?? '', 'Website reviewer nominees', $errors);
    $coordinatorIds = productionUserIds(
        $config['ISKCON_COMMUNICATION_ALLOWED_USER_IDS'] ?? '',
        'Communication coordinator nominees',
        $errors
    );
    $approverIds = productionUserIds(
        $config['ISKCON_COMMUNICATION_APPROVER_USER_IDS'] ?? '',
        'Communication approver nominees',
        $errors
    );
    productionUserIds($config['ISKCON_OPERATIONS_ADMIN_USER_IDS'] ?? '', 'Operations administrator nominees', $errors);
    productionUserIds($config['ISKCON_OPERATIONS_PROGRAM_USER_IDS'] ?? '', 'Program coordinator nominees', $errors);
    productionUserIds($config['ISKCON_OPERATIONS_VOLUNTEER_USER_IDS'] ?? '', 'Volunteer coordinator nominees', $errors);
    productionUserIds($config['ISKCON_OPERATIONS_CARE_USER_IDS'] ?? '', 'Devotee-care nominees', $errors);
    productionUserIds($config['ISKCON_OPERATIONS_FINANCE_USER_IDS'] ?? '', 'Finance nominees', $errors);
    productionUserIds($config['ISKCON_OPERATIONS_PUBLISHER_USER_IDS'] ?? '', 'Website publisher nominees', $errors);
    if ($coordinatorIds !== [] && $approverIds !== [] && array_intersect($coordinatorIds, $approverIds) !== []) {
        $errors[] = 'Communication coordinators and approvers must be different people.';
    }
    unset($adminIds, $reviewerIds);

    foreach (['CHURCHCRM_IMAGE', 'INTAKE_IMAGE', 'CAMPAIGN_IMAGE', 'OPERATIONS_IMAGE', 'MARIADB_IMAGE'] as $key) {
        $image = trim($config[$key] ?? '');
        if ($image !== '' && (str_ends_with($image, ':latest') || (!str_contains($image, ':') && !str_contains($image, '@')))) {
            $errors[] = "{$key} must use an explicit non-latest tag or digest.";
        }
    }

    if (!$checkFilesystem) {
        return $errors;
    }

    foreach (['SECRET_DIR', 'STATE_DIR', 'BACKUP_DIR'] as $key) {
        $directory = trim($config[$key] ?? '');
        if (!is_dir($directory)) {
            $errors[] = "{$key} does not exist; prepare the host directories first.";
            continue;
        }
        if (!is_readable($directory) || !is_writable($directory) || !productionSecretFileIsPrivate($directory)) {
            $errors[] = "{$key} must be readable, writable, and inaccessible to group/other users.";
        }
    }

    $secretDirectory = rtrim(trim($config['SECRET_DIR'] ?? ''), '/');
    $secretNames = [
        'churchcrm_db_password',
        'mysql_root_password',
        'intake_hash_key',
        'review_sso_key',
        'campaign_sso_key',
        'operations_sso_key',
    ];
    $secretFingerprints = [];
    foreach ($secretNames as $name) {
        $path = $secretDirectory . '/' . $name;
        if (!is_file($path) || is_link($path) || !is_readable($path) || !productionSecretFileIsPrivate($path)) {
            $errors[] = "Secret {$name} must be a private, readable regular file.";
            continue;
        }
        $value = trim((string) file_get_contents($path));
        if (strlen($value) < 32 || strlen($value) > 8192 || preg_match('/change|example|replace|production/i', $value) === 1) {
            $errors[] = "Secret {$name} is too short or looks like a placeholder.";
            continue;
        }
        $secretFingerprints[hash('sha256', $value)][] = $name;
    }
    foreach ($secretFingerprints as $names) {
        if (count($names) > 1) {
            $errors[] = 'Production secrets must be unique; repeated value found for ' . implode(' and ', $names) . '.';
        }
    }

    $identityPath = $secretDirectory . '/backup_age_identity';
    $identity = is_file($identityPath) && is_readable($identityPath)
        ? trim((string) file_get_contents($identityPath))
        : '';
    if (
        !is_file($identityPath)
        || is_link($identityPath)
        || !is_readable($identityPath)
        || !productionSecretFileIsPrivate($identityPath)
        || !str_starts_with($identity, 'AGE-SECRET-KEY-1')
    ) {
        $errors[] = 'backup_age_identity must be a private age identity file.';
    }

    if ($memberApiConfigured) {
        $publicKeyPath = rtrim(trim($config['STATE_DIR'] ?? ''), '/') . '/operations/member-api-public.pem';
        if (is_link($publicKeyPath) || !is_file($publicKeyPath) || !is_readable($publicKeyPath)) {
            $errors[] = 'Member API public key must exist at STATE_DIR/operations/member-api-public.pem.';
        } else {
            $size = filesize($publicKeyPath);
            $pem = file_get_contents($publicKeyPath);
            $publicKey = is_string($pem) ? openssl_pkey_get_public($pem) : false;
            $details = $publicKey === false ? false : openssl_pkey_get_details($publicKey);
            if (!is_int($size)
                || $size < 256
                || $size > 65536
                || !is_array($details)
                || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA
                || (int) ($details['bits'] ?? 0) < 2048
            ) {
                $errors[] = 'Member API public key is not a readable RSA public key.';
            }
        }
    }

    return $errors;
}

function productionExecutableExists(string $name): bool
{
    foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
        $candidate = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $name;
        if (is_file($candidate) && is_executable($candidate)) {
            return true;
        }
    }

    return false;
}

function runProductionReadinessCli(array $arguments): int
{
    $envFile = '';
    $checkFilesystem = true;
    $checkRuntime = true;
    for ($index = 1; $index < count($arguments); $index++) {
        $argument = $arguments[$index];
        if ($argument === '--skip-filesystem') {
            $checkFilesystem = false;
        } elseif ($argument === '--skip-runtime') {
            $checkRuntime = false;
        } elseif ($argument === '--env-file' && isset($arguments[$index + 1])) {
            $envFile = $arguments[++$index];
        } elseif (str_starts_with($argument, '--env-file=')) {
            $envFile = substr($argument, strlen('--env-file='));
        } else {
            fwrite(STDERR, "Usage: php scripts/iskcon-production-readiness.php --env-file PATH [--skip-filesystem] [--skip-runtime]\n");
            return 2;
        }
    }
    if ($envFile === '') {
        fwrite(STDERR, "A production --env-file is required.\n");
        return 2;
    }
    try {
        $config = parseProductionEnvFile($envFile);
    } catch (RuntimeException $error) {
        fwrite(STDERR, 'Production readiness failed: ' . $error->getMessage() . "\n");
        return 1;
    }
    $errors = validateProductionConfiguration($config, $checkFilesystem);
    if ($checkRuntime) {
        foreach (['age', 'curl', 'docker'] as $executable) {
            if (!productionExecutableExists($executable)) {
                $errors[] = "Required server command is unavailable: {$executable}.";
            }
        }
    }
    $permissions = fileperms($envFile);
    if (is_int($permissions) && ($permissions & 0077) !== 0) {
        $errors[] = 'The production environment file must not be accessible to group/other users.';
    }
    if ($errors !== []) {
        fwrite(STDERR, "Production readiness failed:\n");
        foreach ($errors as $error) {
            fwrite(STDERR, "- {$error}\n");
        }
        return 1;
    }

    fwrite(STDOUT, "Production readiness check passed without displaying any secret values.\n");
    return 0;
}

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    exit(runProductionReadinessCli($argv));
}
