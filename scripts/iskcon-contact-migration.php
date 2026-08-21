#!/usr/bin/env php
<?php

declare(strict_types=1);

use Iskcon\PublicIntake\ContactMigrationException;
use Iskcon\PublicIntake\JsonlContactMigrationBatchStore;
use Iskcon\PublicIntake\JsonlSubmissionStore;

use function Iskcon\PublicIntake\buildContactMigrationPlan;
use function Iskcon\PublicIntake\commitContactMigrationPlan;
use function Iskcon\Shared\readSecret;

require_once __DIR__ . '/iskcon-contact-stage.php';
require_once dirname(__DIR__) . '/integrations/public-intake/src/Intake.php';
require_once dirname(__DIR__) . '/integrations/public-intake/src/ContactMigration.php';
require_once dirname(__DIR__) . '/integrations/shared/Secrets.php';

/** @return never */
function iskconContactMigrationUsage(int $exitCode = 0): void
{
    $stream = $exitCode === 0 ? STDOUT : STDERR;
    fwrite($stream, <<<'USAGE'
Prepare existing contacts for the nominated-staff review queue.

Usage:
  php scripts/iskcon-contact-migration.php \
    --input=google-sheets:.local/contact-imports/incoming/congregation.csv \
    --input=email-list:.local/contact-imports/incoming/newsletter.csv \
    --input=whatsapp:.local/contact-imports/incoming/whatsapp-roster.csv

The default is a read-only preview. After checking its counts, run the same
command with --commit to append non-held contacts to the private review queue.

Optional:
  --label="Initial contact migration"
  --queue=.local/public-intake/submissions.jsonl
  --ledger=.local/contact-imports/review/migration-batches.jsonl
  --manifest=.local/contact-imports/review/migration-manifest.json
  --commit

All source files must remain under .local/contact-imports/. A committed batch
is repeat-safe: running the same inputs again does not queue the same contacts
twice. Any held contact stops the entire commit until it is corrected.
USAGE
    );
    fwrite($stream, "\n");
    exit($exitCode);
}

/**
 * @return array{
 *   inputs: array<int, array{source: string, path: string}>,
 *   label: string,
 *   queue: string,
 *   ledger: string,
 *   manifest: string,
 *   commit: bool
 * }
 */
function iskconParseContactMigrationArguments(array $argv): array
{
    $arguments = [
        'inputs' => [],
        'label' => 'Initial contact migration',
        'queue' => '.local/public-intake/submissions.jsonl',
        'ledger' => '.local/contact-imports/review/migration-batches.jsonl',
        'manifest' => '.local/contact-imports/review/migration-manifest.json',
        'commit' => false,
    ];
    $seenSources = [];
    foreach (array_slice($argv, 1) as $argument) {
        if ($argument === '--help' || $argument === '-h') {
            iskconContactMigrationUsage();
        }
        if ($argument === '--commit') {
            $arguments['commit'] = true;
            continue;
        }
        if (str_starts_with($argument, '--input=')) {
            $specification = substr($argument, strlen('--input='));
            $separator = strpos($specification, ':');
            if ($separator === false) {
                throw new InvalidArgumentException('Each --input must use SOURCE:PATH.');
            }
            $source = substr($specification, 0, $separator);
            $path = substr($specification, $separator + 1);
            if (!in_array($source, ISKCON_SUPPORTED_CONTACT_SOURCES, true) || $path === '') {
                throw new InvalidArgumentException('A migration input has an unsupported source or empty path.');
            }
            if (isset($seenSources[$source])) {
                throw new InvalidArgumentException(
                    "Use one {$source} file per batch so every source-row reference remains unambiguous."
                );
            }
            $seenSources[$source] = true;
            $arguments['inputs'][] = compact('source', 'path');
            continue;
        }
        foreach (['label', 'queue', 'ledger', 'manifest'] as $option) {
            $prefix = "--{$option}=";
            if (str_starts_with($argument, $prefix)) {
                $arguments[$option] = substr($argument, strlen($prefix));
                continue 2;
            }
        }
        throw new InvalidArgumentException("Unknown argument: {$argument}");
    }
    if ($arguments['inputs'] === []) {
        throw new InvalidArgumentException('At least one --input is required.');
    }

    return $arguments;
}

function iskconAssertPrivateMigrationQueuePath(string $path, string $root): string
{
    $absolute = iskconAbsolutePath($path, $root);
    $privateRoot = $root . '/.local/public-intake/';
    $normalized = str_replace(['//', '/./'], '/', $absolute);
    if (!str_starts_with($normalized, $privateRoot) || str_contains($normalized, '/../')) {
        throw new ContactMigrationException('The migration queue must remain under .local/public-intake/.');
    }

    return $normalized;
}

/** @return array{source: string, sha256: string, bytes: int, rows: int} */
function iskconContactMigrationEvidence(string $source, string $path): array
{
    $sha256 = hash_file('sha256', $path);
    $bytes = filesize($path);
    if (!is_string($sha256) || !is_int($bytes) || $bytes < 1) {
        throw new ContactMigrationException('A migration source file could not be fingerprinted.');
    }

    return [
        'source' => $source,
        'sha256' => $sha256,
        'bytes' => $bytes,
        'rows' => count(iskconReadContactCsv($path)),
    ];
}

/** @param array<string, mixed> $manifest */
function iskconWriteContactMigrationManifest(string $path, array $manifest): void
{
    $directory = dirname($path);
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new ContactMigrationException('Unable to create the private migration review directory.');
    }
    chmod($directory, 0700);
    $encoded = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    if (file_put_contents($path, $encoded, LOCK_EX) !== strlen($encoded)) {
        throw new ContactMigrationException('Unable to write the private migration manifest.');
    }
    chmod($path, 0600);
}

function iskconContactMigrationMain(array $argv): int
{
    try {
        $arguments = iskconParseContactMigrationArguments($argv);
        $projectRoot = dirname(__DIR__);
        $inputs = [];
        $evidence = [];
        foreach ($arguments['inputs'] as $input) {
            $path = iskconAssertPrivateContactPath($input['path'], $projectRoot, true);
            $inputs[] = ['source' => $input['source'], 'path' => $path];
            $evidence[] = iskconContactMigrationEvidence($input['source'], $path);
        }

        $hashKey = readSecret('ISKCON_INTAKE_HASH_KEY');
        if ($hashKey === '' && (getenv('ISKCON_INTAKE_ENV') ?: 'development') !== 'production') {
            $hashKey = 'local-development-key-change-before-production';
        }
        $plan = buildContactMigrationPlan(
            iskconStageContacts($inputs),
            $evidence,
            $hashKey,
            $arguments['label']
        );
        $result = [
            'mode' => $arguments['commit'] ? 'commit' : 'preview',
            'batchId' => $plan['manifest']['batchId'],
            'counts' => $plan['manifest']['counts'],
            'changed' => false,
        ];

        if ($arguments['commit']) {
            $queuePath = iskconAssertPrivateMigrationQueuePath($arguments['queue'], $projectRoot);
            $ledgerPath = iskconAssertPrivateContactPath($arguments['ledger'], $projectRoot, false);
            $manifestPath = iskconAssertPrivateContactPath($arguments['manifest'], $projectRoot, false);
            $commit = commitContactMigrationPlan(
                $plan,
                new JsonlSubmissionStore($queuePath),
                new JsonlContactMigrationBatchStore($ledgerPath)
            );
            if ($commit['batchRecorded']) {
                iskconWriteContactMigrationManifest($manifestPath, $plan['manifest']);
            }
            $result['changed'] = $commit['queued'] > 0 || $commit['batchRecorded'];
            $result['queue'] = $commit;
            $result['next'] = 'Nominated staff must review every queued contact before ChurchCRM import.';
        } else {
            $result['next'] = (int) $plan['manifest']['counts']['hold'] > 0
                ? 'Resolve all held rows before committing this batch.'
                : 'Review the counts, then rerun the same command with --commit.';
        }

        echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        return 0;
    } catch (Throwable $error) {
        fwrite(STDERR, 'Contact migration failed: ' . $error->getMessage() . "\n");
        return 1;
    }
}

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    exit(iskconContactMigrationMain($argv));
}
