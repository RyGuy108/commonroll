#!/usr/bin/env php
<?php

declare(strict_types=1);

// Import rehearsal: three made-up exports with overlaps, missing details and mixed consent,
// staged the way a real export would be. Every name, email and 555-01xx number is fictional.

require dirname(__DIR__, 2) . '/scripts/iskcon-contact-stage.php';

function rehearsalFail(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

$fixtures = __DIR__ . '/fixtures/rehearsal';
$result = iskconStageContacts([
    ['source' => 'google-sheets', 'path' => $fixtures . '/google-sheets.csv'],
    ['source' => 'email-list', 'path' => $fixtures . '/email-list.csv'],
    ['source' => 'whatsapp', 'path' => $fixtures . '/whatsapp-roster.csv'],
]);
$summary = $result['summary'];

$expectedSummary = [
    'inputRows' => 34,
    'uniqueContacts' => 24,
    'duplicatesMerged' => 10,
    'stagedForImport' => 22,
    'ready' => 11,
    'review' => 11,
    'hold' => 2,
];
if ($summary !== $expectedSummary) {
    rehearsalFail("Unexpected rehearsal summary:\n" . json_encode($summary, JSON_PRETTY_PRINT));
}

// The reconciliation an administrator does before importing.
if ($summary['uniqueContacts'] + $summary['duplicatesMerged'] !== $summary['inputRows']) {
    rehearsalFail('Unique contacts plus merged duplicates do not add up to the input rows.');
}
if ($summary['ready'] + $summary['review'] + $summary['hold'] !== $summary['uniqueContacts']) {
    rehearsalFail('Ready, review and hold do not add up to the unique contacts.');
}
if ($summary['ready'] + $summary['review'] !== $summary['stagedForImport'] || count($result['staged']) !== $summary['stagedForImport']) {
    rehearsalFail('The staged file does not hold exactly the ready and review contacts.');
}

$emailOk = 0;
$textOk = 0;
foreach ($result['staged'] as $row) {
    // The review step skips rows without both names, so none may reach the staged file.
    if ($row['FirstName'] === '' || $row['LastName'] === '') {
        rehearsalFail('A staged row is missing a first or last name.');
    }
    if ($row['Email'] === '' && $row['MobilePhone'] === '') {
        rehearsalFail("A staged row has no way to reach {$row['FirstName']} {$row['LastName']}.");
    }
    $wantEmail = $row['Email Consent (Person Custom)'] === 'Confirmed' ? 'Yes' : '';
    $wantText = $row['WhatsApp Consent (Person Custom)'] === 'Confirmed' ? 'Yes' : '';
    if ($row['Email OK (Person Property)'] !== $wantEmail || $row['Text OK (Person Property)'] !== $wantText) {
        rehearsalFail("Email OK or Text OK does not follow confirmed consent for {$row['FirstName']} {$row['LastName']}.");
    }
    $emailOk += $wantEmail === 'Yes' ? 1 : 0;
    $textOk += $wantText === 'Yes' ? 1 : 0;
}
if ($emailOk !== 11 || $textOk !== 10) {
    rehearsalFail("Expected 11 Email OK and 10 Text OK, got {$emailOk} and {$textOk}.");
}

$held = array_values(array_filter($result['review'], static fn (array $row): bool => $row['Status'] === 'hold'));
$heldIssues = implode(' ', array_column($held, 'Issues'));
foreach (['missing_contact_method', 'missing_last_name'] as $issue) {
    if (!str_contains($heldIssues, $issue)) {
        rehearsalFail("Expected a held row with {$issue}.");
    }
}

echo "ISKCON contact import rehearsal passed: {$summary['inputRows']} rows in, {$summary['stagedForImport']} staged, {$summary['hold']} held.\n";
