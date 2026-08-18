#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once __DIR__ . '/iskcon-contact-stage.php';

const ISKCON_PUBLIC_INTAKE_EXPORT_HEADERS = [
    'First Name',
    'Last Name',
    'Email',
    'Mobile Phone',
    'Email Consent',
    'WhatsApp Consent',
    'Interests',
    'Submission ID',
    'Submitted At',
    'Review Flags',
];

/** @return never */
function iskconPublicIntakeExportUsage(int $exitCode = 0): void
{
    $stream = $exitCode === 0 ? STDOUT : STDERR;
    fwrite($stream, <<<'USAGE'
Export pending public website submissions into the private Phase 2 staging area.

Usage:
  php scripts/iskcon-public-intake-export.php

Optional:
  --input=.local/public-intake/submissions.jsonl
  --output=.local/contact-imports/incoming/website-signups.csv

The export is repeatable and does not modify or delete the intake queue. Review
the generated CSV, then stage it with:

  php scripts/iskcon-contact-stage.php \
    --input=website:.local/contact-imports/incoming/website-signups.csv
USAGE
    );
    fwrite($stream, "\n");
    exit($exitCode);
}

/** @return array{input: string, output: string} */
function iskconParsePublicIntakeExportArguments(array $argv): array
{
    $arguments = [
        'input' => '.local/public-intake/submissions.jsonl',
        'output' => '.local/contact-imports/incoming/website-signups.csv',
    ];

    foreach (array_slice($argv, 1) as $argument) {
        if ($argument === '--help' || $argument === '-h') {
            iskconPublicIntakeExportUsage();
        }
        foreach (['input', 'output'] as $option) {
            $prefix = "--{$option}=";
            if (str_starts_with($argument, $prefix)) {
                $arguments[$option] = substr($argument, strlen($prefix));
                continue 2;
            }
        }
        throw new InvalidArgumentException("Unknown argument: {$argument}");
    }

    return $arguments;
}

function iskconAssertPrivateIntakePath(string $path, string $root, bool $mustExist): string
{
    $absolute = iskconAbsolutePath($path, $root);
    $privateRoot = $root . '/.local/public-intake/';
    $normalized = str_replace(['//', '/./'], '/', $absolute);

    if (!str_starts_with($normalized, $privateRoot) || str_contains($normalized, '/../')) {
        throw new RuntimeException('Public intake files must remain under .local/public-intake/.');
    }
    if ($mustExist && !is_file($normalized)) {
        throw new RuntimeException("Public intake queue does not exist: {$path}");
    }

    return $normalized;
}

/** @return array<int, array<string, mixed>> */
function iskconReadPublicIntakeQueue(string $path): array
{
    $handle = fopen($path, 'rb');
    if ($handle === false) {
        throw new RuntimeException('Unable to read the private public intake queue.');
    }

    $records = [];
    $lineNumber = 0;
    try {
        while (($line = fgets($handle)) !== false) {
            $lineNumber++;
            if (trim($line) === '') {
                continue;
            }
            try {
                $record = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $error) {
                throw new RuntimeException("Invalid JSON on intake queue line {$lineNumber}.", 0, $error);
            }
            if (!is_array($record)) {
                throw new RuntimeException("Invalid intake record on queue line {$lineNumber}.");
            }
            $records[] = $record;
        }
    } finally {
        fclose($handle);
    }

    return $records;
}

/**
 * @param array<int, array<string, mixed>> $records
 * @return array<int, array<string, string>>
 */
function iskconExportPublicIntakeRows(array $records): array
{
    $rows = [];
    foreach ($records as $record) {
        if (($record['status'] ?? '') !== 'pending_review' || ($record['source'] ?? '') !== 'website') {
            continue;
        }

        $contact = is_array($record['contact'] ?? null) ? $record['contact'] : [];
        $consent = is_array($record['consent'] ?? null) ? $record['consent'] : [];
        $interests = is_array($record['interests'] ?? null) ? $record['interests'] : [];
        $reviewFlags = is_array($record['reviewFlags'] ?? null) ? $record['reviewFlags'] : [];

        $rows[] = [
            'First Name' => iskconCleanContactText((string) ($contact['firstName'] ?? '')),
            'Last Name' => iskconCleanContactText((string) ($contact['lastName'] ?? '')),
            'Email' => iskconCleanContactText((string) ($contact['email'] ?? '')),
            'Mobile Phone' => iskconCleanContactText((string) ($contact['mobilePhone'] ?? '')),
            'Email Consent' => ucfirst(iskconCleanContactText((string) ($consent['email'] ?? 'unknown'))),
            'WhatsApp Consent' => ucfirst(iskconCleanContactText((string) ($consent['whatsApp'] ?? 'unknown'))),
            'Interests' => implode('; ', array_map('strval', $interests)),
            'Submission ID' => iskconCleanContactText((string) ($record['id'] ?? '')),
            'Submitted At' => iskconCleanContactText((string) ($record['submittedAt'] ?? '')),
            'Review Flags' => implode('; ', array_map('strval', $reviewFlags)),
        ];
    }

    return $rows;
}

function iskconPublicIntakeExportMain(array $argv): int
{
    try {
        $arguments = iskconParsePublicIntakeExportArguments($argv);
        $projectRoot = dirname(__DIR__);
        $inputPath = iskconAssertPrivateIntakePath($arguments['input'], $projectRoot, true);
        $outputPath = iskconAssertPrivateContactPath($arguments['output'], $projectRoot, false);
        $rows = iskconExportPublicIntakeRows(iskconReadPublicIntakeQueue($inputPath));

        iskconWriteContactCsv($outputPath, ISKCON_PUBLIC_INTAKE_EXPORT_HEADERS, $rows);
        echo json_encode([
            'pendingWebsiteSubmissions' => count($rows),
            'output' => $arguments['output'],
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
        echo "Review the CSV before running the website source through contact staging.\n";
        return 0;
    } catch (Throwable $error) {
        fwrite(STDERR, 'Public intake export failed: ' . $error->getMessage() . "\n");
        return 1;
    }
}

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    exit(iskconPublicIntakeExportMain($argv));
}
