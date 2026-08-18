#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once __DIR__ . '/iskcon-contact-stage.php';
require_once dirname(__DIR__) . '/integrations/public-intake/src/Intake.php';
require_once dirname(__DIR__) . '/integrations/public-intake/src/Review.php';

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
Export approved public website submissions into the private Phase 2 staging area.

Usage:
  php scripts/iskcon-public-intake-export.php

Optional:
  --input=.local/public-intake/submissions.jsonl
  --decisions=.local/public-intake/review-decisions.jsonl
  --receipts=.local/public-intake/import-receipts.jsonl
  --output=.local/contact-imports/incoming/website-signups.csv

Only submissions whose latest review decision is approved and which are not
already linked to ChurchCRM are exported. The export is repeatable and does not
modify or delete the intake, decision, or import-receipt logs.
Review the generated CSV, then stage it with:

  php scripts/iskcon-contact-stage.php \
    --input=website:.local/contact-imports/incoming/website-signups.csv
USAGE
    );
    fwrite($stream, "\n");
    exit($exitCode);
}

/** @return array{input: string, decisions: string, receipts: string, output: string} */
function iskconParsePublicIntakeExportArguments(array $argv): array
{
    $arguments = [
        'input' => '.local/public-intake/submissions.jsonl',
        'decisions' => '.local/public-intake/review-decisions.jsonl',
        'receipts' => '.local/public-intake/import-receipts.jsonl',
        'output' => '.local/contact-imports/incoming/website-signups.csv',
    ];

    foreach (array_slice($argv, 1) as $argument) {
        if ($argument === '--help' || $argument === '-h') {
            iskconPublicIntakeExportUsage();
        }
        foreach (['input', 'decisions', 'receipts', 'output'] as $option) {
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

function iskconPublicIntakeExportMain(array $argv): int
{
    try {
        $arguments = iskconParsePublicIntakeExportArguments($argv);
        $projectRoot = dirname(__DIR__);
        $inputPath = iskconAssertPrivateIntakePath($arguments['input'], $projectRoot, true);
        $decisionPath = iskconAssertPrivateIntakePath($arguments['decisions'], $projectRoot, false);
        $receiptPath = iskconAssertPrivateIntakePath($arguments['receipts'], $projectRoot, false);
        $outputPath = iskconAssertPrivateContactPath($arguments['output'], $projectRoot, false);
        $latestDecisions = (new \Iskcon\PublicIntake\JsonlReviewDecisionStore($decisionPath))
            ->latestBySubmissionId();
        $latestImports = (new \Iskcon\PublicIntake\JsonlContactImportReceiptStore($receiptPath))
            ->latestBySubmissionId();
        $rows = \Iskcon\PublicIntake\approvedIntakeExportRows(
            iskconReadPublicIntakeQueue($inputPath),
            $latestDecisions,
            $latestImports
        );

        iskconWriteContactCsv($outputPath, ISKCON_PUBLIC_INTAKE_EXPORT_HEADERS, $rows);
        echo json_encode([
            'approvedWebsiteSubmissions' => count($rows),
            'output' => $arguments['output'],
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
        echo "Only approved, not-yet-imported submissions were exported. Review the CSV before contact staging.\n";
        return 0;
    } catch (Throwable $error) {
        fwrite(STDERR, 'Public intake export failed: ' . $error->getMessage() . "\n");
        return 1;
    }
}

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    exit(iskconPublicIntakeExportMain($argv));
}
