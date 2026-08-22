#!/usr/bin/env php
<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/scripts/iskcon-production-readiness.php';

function productionReadinessAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function productionReadinessRemoveDirectory(string $path): void
{
    if (!is_dir($path)) {
        return;
    }
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $target = $path . '/' . $entry;
        if (is_dir($target) && !is_link($target)) {
            productionReadinessRemoveDirectory($target);
        } else {
            unlink($target);
        }
    }
    rmdir($path);
}

$temporaryDirectory = sys_get_temp_dir() . '/iskcon-production-readiness-' . bin2hex(random_bytes(5));
$secretDirectory = $temporaryDirectory . '/secrets';
$stateDirectory = $temporaryDirectory . '/state';
$backupDirectory = $temporaryDirectory . '/backups';
foreach ([$temporaryDirectory, $secretDirectory, $stateDirectory, $backupDirectory] as $directory) {
    mkdir($directory, 0700);
    chmod($directory, 0700);
}

$secretNames = [
    'churchcrm_db_password',
    'mysql_root_password',
    'intake_hash_key',
    'review_sso_key',
    'campaign_sso_key',
    'operations_sso_key',
];
foreach ($secretNames as $index => $name) {
    file_put_contents($secretDirectory . '/' . $name, hash('sha256', $name . '|' . $index . '|fixture'));
    chmod($secretDirectory . '/' . $name, 0600);
}
file_put_contents($secretDirectory . '/backup_age_identity', 'AGE-SECRET-KEY-1TESTFIXTUREONLY');
chmod($secretDirectory . '/backup_age_identity', 0600);

$config = [
    'CRM_DOMAIN' => 'crm.roundrockiskcon.com',
    'INTAKE_DOMAIN' => 'join.roundrockiskcon.com',
    'CAMPAIGN_DOMAIN' => 'campaigns.roundrockiskcon.com',
    'OPERATIONS_DOMAIN' => 'community.roundrockiskcon.com',
    'ACME_EMAIL' => 'operations@roundrockiskcon.com',
    'CRM_HTTP_PORT' => '8080',
    'INTAKE_HTTP_PORT' => '8081',
    'CAMPAIGN_HTTP_PORT' => '8082',
    'OPERATIONS_HTTP_PORT' => '8083',
    'CHURCHCRM_IMAGE' => 'iskcon-round-rock/churchcrm:phase-11',
    'INTAKE_IMAGE' => 'iskcon-round-rock/public-intake:phase-11',
    'CAMPAIGN_IMAGE' => 'iskcon-round-rock/communication-approval:phase-8',
    'OPERATIONS_IMAGE' => 'iskcon-round-rock/temple-operations:phase-10',
    'MARIADB_IMAGE' => 'mariadb:10.11',
    'SECRET_DIR' => $secretDirectory,
    'STATE_DIR' => $stateDirectory,
    'BACKUP_DIR' => $backupDirectory,
    'BACKUP_RETENTION_DAYS' => '35',
    'BACKUP_AGE_RECIPIENT' => 'age1qqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqq',
    'ISKCON_INTAKE_ALLOWED_ORIGINS' => 'https://www.roundrockiskcon.com,https://roundrockiskcon.com',
    'ISKCON_INTAKE_EMBED_ORIGINS' => 'https://www.roundrockiskcon.com,https://roundrockiskcon.com',
    'ISKCON_OPERATIONS_ALLOWED_ORIGINS' => 'https://www.roundrockiskcon.com,https://roundrockiskcon.com',
    'ISKCON_OPERATIONS_EMBED_ORIGINS' => 'https://www.roundrockiskcon.com,https://roundrockiskcon.com',
    'ISKCON_ADMIN_USER_IDS' => '101,102',
    'ISKCON_REVIEW_ALLOWED_USER_IDS' => '101,103',
    'ISKCON_COMMUNICATION_ALLOWED_USER_IDS' => '104,105',
    'ISKCON_COMMUNICATION_APPROVER_USER_IDS' => '106,107',
    'ISKCON_OPERATIONS_ADMIN_USER_IDS' => '101,102',
    'ISKCON_OPERATIONS_PROGRAM_USER_IDS' => '108,109',
    'ISKCON_OPERATIONS_VOLUNTEER_USER_IDS' => '110,111',
    'ISKCON_OPERATIONS_CARE_USER_IDS' => '112,113',
    'ISKCON_OPERATIONS_FINANCE_USER_IDS' => '114,115',
    'ISKCON_OPERATIONS_PUBLISHER_USER_IDS' => '116,117',
];

try {
    $errors = validateProductionConfiguration($config);
    productionReadinessAssert($errors === [], 'A valid production configuration was rejected: ' . implode(' | ', $errors));

    $invalidDomain = $config;
    $invalidDomain['CRM_DOMAIN'] = 'crm.example.org';
    productionReadinessAssert(
        validateProductionConfiguration($invalidDomain, false) !== [],
        'An example production domain was accepted.'
    );

    $overlappingRoles = $config;
    $overlappingRoles['ISKCON_COMMUNICATION_APPROVER_USER_IDS'] = '105,107';
    productionReadinessAssert(
        in_array(
            'Communication coordinators and approvers must be different people.',
            validateProductionConfiguration($overlappingRoles, false),
            true
        ),
        'Overlapping campaign roles were accepted.'
    );

    $insecureOrigin = $config;
    $insecureOrigin['ISKCON_INTAKE_ALLOWED_ORIGINS'] = 'http://www.roundrockiskcon.com';
    productionReadinessAssert(
        validateProductionConfiguration($insecureOrigin, false) !== [],
        'An insecure public website origin was accepted.'
    );

    $unapprovedEmbedOrigin = $config;
    $unapprovedEmbedOrigin['ISKCON_OPERATIONS_EMBED_ORIGINS'] = 'https://www.roundrockiskcon.com,https://unapproved.roundrockiskcon.com';
    productionReadinessAssert(
        in_array(
            'ISKCON_OPERATIONS_EMBED_ORIGINS must be a subset of ISKCON_OPERATIONS_ALLOWED_ORIGINS.',
            validateProductionConfiguration($unapprovedEmbedOrigin, false),
            true
        ),
        'An unapproved Wix embed origin was accepted.'
    );

    $partialMemberApi = $config;
    $partialMemberApi['ISKCON_MEMBER_API_ISSUER'] = 'https://identity.roundrockiskcon.com';
    productionReadinessAssert(
        str_contains(implode(' ', validateProductionConfiguration($partialMemberApi, false)), 'Member API configuration is incomplete'),
        'An incomplete member API identity configuration was accepted.'
    );

    $insecureMemberApi = $config;
    $insecureMemberApi['ISKCON_MEMBER_API_ISSUER'] = 'http://identity.roundrockiskcon.com';
    $insecureMemberApi['ISKCON_MEMBER_API_AUDIENCE'] = 'iskcon-round-rock-member';
    $insecureMemberApi['ISKCON_MEMBER_API_ALLOWED_ORIGINS'] = 'http://portal.roundrockiskcon.com';
    productionReadinessAssert(
        str_contains(implode(' ', validateProductionConfiguration($insecureMemberApi, false)), 'HTTPS'),
        'An insecure member API identity or browser origin was accepted.'
    );

    copy($secretDirectory . '/review_sso_key', $secretDirectory . '/campaign_sso_key');
    chmod($secretDirectory . '/campaign_sso_key', 0600);
    productionReadinessAssert(
        str_contains(implode(' ', validateProductionConfiguration($config)), 'Production secrets must be unique'),
        'A repeated production secret was accepted.'
    );

    $envPath = $temporaryDirectory . '/valid.env';
    file_put_contents($envPath, "CRM_DOMAIN=crm.roundrockiskcon.com\nACME_EMAIL='operations@roundrockiskcon.com'\n");
    $parsed = parseProductionEnvFile($envPath);
    productionReadinessAssert(
        $parsed['CRM_DOMAIN'] === 'crm.roundrockiskcon.com'
        && $parsed['ACME_EMAIL'] === 'operations@roundrockiskcon.com',
        'The production environment parser changed values.'
    );

    $compose = (string) file_get_contents(dirname(__DIR__, 2) . '/deploy/production/compose.yaml');
    productionReadinessAssert(
        !preg_match('/database:\n(?:(?:.|\n)*?)\n  [a-z-]+:\n/', $compose, $match)
        || !str_contains($match[0], 'ports:'),
        'The production database exposes a host port.'
    );
    productionReadinessAssert(
        substr_count($compose, '127.0.0.1:${') === 4,
        'Production web ports are not all restricted to loopback.'
    );
    foreach (['crm-edge', 'intake-edge', 'campaign-edge', 'operations-edge'] as $network) {
        productionReadinessAssert(
            substr_count($compose, "      - {$network}\n") === 1,
            "Production service network is missing or shared unexpectedly: {$network}."
        );
    }
    productionReadinessAssert(
        preg_match_all('/\$\{STATE_DIR(?::[^}]*)?\}\/operations:\/var\/lib\/iskcon\/operations/', $compose) === 2,
        'The CRM and public service do not share the private Operations state mount.'
    );
    productionReadinessAssert(
        str_contains($compose, 'ISKCON_OPERATIONS_LIBRARY_PATH: /opt/iskcon/temple-operations'),
        'The native CRM workspace library path is not configured.'
    );
    productionReadinessAssert(
        str_contains($compose, 'ISKCON_INTAKE_EMBED_ORIGINS: ${ISKCON_INTAKE_EMBED_ORIGINS:')
        && str_contains($compose, 'ISKCON_OPERATIONS_EMBED_ORIGINS: ${ISKCON_OPERATIONS_EMBED_ORIGINS:'),
        'Production services do not require separate Wix embed allowlists.'
    );
    productionReadinessAssert(
        str_contains($compose, 'ISKCON_INTAKE_PUBLIC_ORIGIN: https://${INTAKE_DOMAIN:')
        && str_contains($compose, 'ISKCON_OPERATIONS_PUBLIC_ORIGIN: https://${OPERATIONS_DOMAIN:'),
        'Production public forms do not use canonical service origins.'
    );
    productionReadinessAssert(
        str_contains($compose, 'ISKCON_MEMBER_API_PUBLIC_KEY_FILE: /var/lib/iskcon/operations/member-api-public.pem')
        && str_contains($compose, 'ISKCON_MEMBER_API_ALLOWED_ORIGINS: ${ISKCON_MEMBER_API_ALLOWED_ORIGINS:-}'),
        'The private member API production boundary is not configured.'
    );

    echo "ISKCON production readiness tests passed.\n";
} finally {
    productionReadinessRemoveDirectory($temporaryDirectory);
}
