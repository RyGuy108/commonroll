#!/usr/bin/env php
<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/scripts/iskcon-contact-stage.php';

$fixtures = __DIR__ . '/fixtures';
$result = iskconStageContacts([
    ['source' => 'google-sheets', 'path' => $fixtures . '/google-sheets-contacts.csv'],
    ['source' => 'email-list', 'path' => $fixtures . '/email-list-contacts.csv'],
    ['source' => 'whatsapp', 'path' => $fixtures . '/whatsapp-contacts.csv'],
]);

$expectedSummary = [
    'inputRows' => 5,
    'uniqueContacts' => 3,
    'duplicatesMerged' => 2,
    'stagedForImport' => 2,
    'ready' => 1,
    'review' => 1,
    'hold' => 1,
];

if ($result['summary'] !== $expectedSummary) {
    fwrite(STDERR, "Unexpected contact staging summary:\n");
    fwrite(STDERR, json_encode($result['summary'], JSON_PRETTY_PRINT) . "\n");
    exit(1);
}

$radha = null;
foreach ($result['staged'] as $row) {
    if ($row['Email'] === 'radha.patel@example.com') {
        $radha = $row;
        break;
    }
}

if ($radha === null) {
    fwrite(STDERR, "The deduplicated Radha Patel contact was not staged.\n");
    exit(1);
}

$assertions = [
    'MobilePhone' => '+15125550101',
    'Contact Source (Person Custom)' => 'Google Sheets; Email List; WhatsApp',
    'Email Consent (Person Custom)' => 'Confirmed',
    'WhatsApp Consent (Person Custom)' => 'Confirmed',
    'Email OK (Person Property)' => 'Yes',
    'Text OK (Person Property)' => 'Yes',
];
foreach ($assertions as $field => $expected) {
    if ($radha[$field] !== $expected) {
        fwrite(STDERR, "Unexpected {$field}: {$radha[$field]}\n");
        exit(1);
    }
}

$miraReview = null;
foreach ($result['review'] as $row) {
    if ($row['FirstName'] === 'Mira') {
        $miraReview = $row;
        break;
    }
}
if ($miraReview === null || $miraReview['Status'] !== 'review' || !str_contains($miraReview['Issues'], 'whatsapp_consent_unknown')) {
    fwrite(STDERR, "WhatsApp consent review was not retained for Mira Shah.\n");
    exit(1);
}

foreach ($result['staged'] as $row) {
    $emailOk = $row['Email Consent (Person Custom)'] === 'Confirmed' ? 'Yes' : '';
    $textOk = $row['WhatsApp Consent (Person Custom)'] === 'Confirmed' ? 'Yes' : '';
    if ($row['Email OK (Person Property)'] !== $emailOk || $row['Text OK (Person Property)'] !== $textOk) {
        fwrite(STDERR, "Email OK or Text OK does not follow confirmed consent for {$row['Email']}.\n");
        exit(1);
    }
}

echo "ISKCON contact staging tests passed.\n";
