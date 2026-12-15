#!/usr/bin/env php
<?php

declare(strict_types=1);

const ISKCON_SUPPORTED_CONTACT_SOURCES = ['google-sheets', 'email-list', 'whatsapp'];

const ISKCON_IMPORT_HEADERS = [
    'FamilyID',
    'FirstName',
    'LastName',
    'Email',
    'MobilePhone',
    'Address1',
    'Address2',
    'City',
    'State',
    'Zip',
    'Country',
    'Classification',
    'FamilyRole',
    'Contact Source (Person Custom)',
    'Email Consent (Person Custom)',
    'WhatsApp Consent (Person Custom)',
    // Yes/blank flags the staff UI plugin's Consent properties read; the custom fields above keep the full answer.
    'Email OK (Person Property)',
    'Text OK (Person Property)',
];

const ISKCON_REVIEW_HEADERS = [
    'Status',
    'Issues',
    'Sources',
    'Source Rows',
    'FirstName',
    'LastName',
    'Email',
    'MobilePhone',
    'Email Consent',
    'WhatsApp Consent',
    'City',
    'State',
];

/** @return never */
function iskconContactUsage(int $exitCode = 0): void
{
    $stream = $exitCode === 0 ? STDOUT : STDERR;
    fwrite($stream, <<<'USAGE'
Stage private contact exports for ChurchCRM without importing them.

Usage:
  php scripts/iskcon-contact-stage.php \
    --input=google-sheets:.local/contact-imports/incoming/sheet.csv \
    --input=email-list:.local/contact-imports/incoming/email-list.csv \
    --input=whatsapp:.local/contact-imports/incoming/whatsapp-roster.csv

Optional:
  --output=.local/contact-imports/staged/churchcrm-ready.csv
  --review=.local/contact-imports/review/contact-review.csv
  --summary=.local/contact-imports/review/summary.json

Every input and output must remain under .local/contact-imports/, which Git
ignores. WhatsApp input must be an approved contact/consent roster, not a chat
history export.
USAGE
    );
    fwrite($stream, "\n");
    exit($exitCode);
}

/**
 * @return array{inputs: array<int, array{source: string, path: string}>, output: string, review: string, summary: string}
 */
function iskconParseContactArguments(array $argv): array
{
    $result = [
        'inputs' => [],
        'output' => '.local/contact-imports/staged/churchcrm-ready.csv',
        'review' => '.local/contact-imports/review/contact-review.csv',
        'summary' => '.local/contact-imports/review/summary.json',
    ];

    foreach (array_slice($argv, 1) as $argument) {
        if ($argument === '--help' || $argument === '-h') {
            iskconContactUsage();
        }
        if (str_starts_with($argument, '--input=')) {
            $spec = substr($argument, strlen('--input='));
            $separator = strpos($spec, ':');
            if ($separator === false) {
                throw new InvalidArgumentException('Each --input must use SOURCE:PATH.');
            }
            $source = substr($spec, 0, $separator);
            $path = substr($spec, $separator + 1);
            if (!in_array($source, ISKCON_SUPPORTED_CONTACT_SOURCES, true)) {
                throw new InvalidArgumentException("Unsupported contact source: {$source}");
            }
            if ($path === '') {
                throw new InvalidArgumentException('An input path cannot be empty.');
            }
            $result['inputs'][] = ['source' => $source, 'path' => $path];
            continue;
        }
        foreach (['output', 'review', 'summary'] as $option) {
            $prefix = "--{$option}=";
            if (str_starts_with($argument, $prefix)) {
                $result[$option] = substr($argument, strlen($prefix));
                continue 2;
            }
        }
        throw new InvalidArgumentException("Unknown argument: {$argument}");
    }

    if ($result['inputs'] === []) {
        throw new InvalidArgumentException('At least one --input is required.');
    }

    return $result;
}

function iskconAbsolutePath(string $path, string $root): string
{
    if (str_starts_with($path, '/')) {
        return $path;
    }
    return $root . '/' . ltrim($path, '/');
}

function iskconAssertPrivateContactPath(string $path, string $root, bool $mustExist): string
{
    $absolute = iskconAbsolutePath($path, $root);
    $privateRoot = $root . '/.local/contact-imports/';
    $normalized = str_replace(['//', '/./'], '/', $absolute);

    if (!str_starts_with($normalized, $privateRoot) || str_contains($normalized, '/../')) {
        throw new RuntimeException('Contact files must remain under .local/contact-imports/.');
    }
    if ($mustExist && !is_file($normalized)) {
        throw new RuntimeException("Contact input does not exist: {$path}");
    }

    return $normalized;
}

function iskconNormalizeHeader(string $header): string
{
    $header = preg_replace('/^\xEF\xBB\xBF/', '', $header) ?? $header;
    return strtolower((string) preg_replace('/[^a-z0-9]+/i', '', trim($header)));
}

function iskconCleanContactText(string $value): string
{
    $value = strip_tags($value);
    $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '';
    return trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
}

/** @param array<string, string> $row */
function iskconContactValue(array $row, array $aliases): string
{
    foreach ($aliases as $alias) {
        $key = iskconNormalizeHeader($alias);
        if (isset($row[$key]) && trim($row[$key]) !== '') {
            return iskconCleanContactText($row[$key]);
        }
    }
    return '';
}

/** @return array{0: string, 1: string} */
function iskconSplitContactName(string $fullName): array
{
    $fullName = iskconCleanContactText($fullName);
    if ($fullName === '') {
        return ['', ''];
    }
    if (str_contains($fullName, ',')) {
        [$last, $first] = array_map('trim', explode(',', $fullName, 2));
        return [$first, $last];
    }
    $parts = preg_split('/\s+/u', $fullName) ?: [];
    if (count($parts) === 1) {
        return [$parts[0], ''];
    }
    $last = (string) array_pop($parts);
    return [implode(' ', $parts), $last];
}

function iskconNormalizeEmail(string $email): ?string
{
    if ($email === '') {
        return '';
    }
    $email = strtolower(trim($email));
    return filter_var($email, FILTER_VALIDATE_EMAIL) === false ? null : $email;
}

function iskconNormalizePhone(string $phone): ?string
{
    if ($phone === '') {
        return '';
    }
    $hasPlus = str_starts_with(trim($phone), '+');
    $digits = preg_replace('/\D+/', '', $phone) ?? '';
    if (strlen($digits) === 10) {
        return '+1' . $digits;
    }
    if (strlen($digits) === 11 && str_starts_with($digits, '1')) {
        return '+' . $digits;
    }
    if ($hasPlus && strlen($digits) >= 8 && strlen($digits) <= 15) {
        return '+' . $digits;
    }
    return null;
}

function iskconNormalizeConsent(string $value): string
{
    $normalized = strtolower(trim($value));
    $normalized = str_replace(['_', '-'], ' ', $normalized);
    if ($normalized === '') {
        return 'unknown';
    }
    if (in_array($normalized, ['yes', 'y', 'true', '1', 'confirmed', 'subscribed', 'opted in', 'opt in'], true)) {
        return 'confirmed';
    }
    if (in_array($normalized, ['no', 'n', 'false', '0', 'declined', 'unsubscribed', 'opted out', 'opt out'], true)) {
        return 'declined';
    }
    return 'unknown';
}

function iskconSourceLabel(string $source): string
{
    return match ($source) {
        'google-sheets' => 'Google Sheets',
        'email-list' => 'Email List',
        'whatsapp' => 'WhatsApp',
        default => $source,
    };
}

/**
 * @return array<int, array<string, string>>
 */
function iskconReadContactCsv(string $path): array
{
    $handle = fopen($path, 'rb');
    if ($handle === false) {
        throw new RuntimeException("Unable to open contact input: {$path}");
    }

    try {
        $rawHeaders = fgetcsv($handle, null, ',', '"', '');
        if ($rawHeaders === false || $rawHeaders === [null]) {
            throw new RuntimeException("Contact input has no CSV header row: {$path}");
        }
        $headers = array_map(
            fn ($header): string => iskconNormalizeHeader((string) $header),
            $rawHeaders
        );
        if (count(array_unique($headers)) !== count($headers)) {
            throw new RuntimeException("Contact input has duplicate normalized headers: {$path}");
        }

        $rows = [];
        while (($values = fgetcsv($handle, null, ',', '"', '')) !== false) {
            if ($values === [null] || array_filter($values, fn ($value) => trim((string) $value) !== '') === []) {
                continue;
            }
            $values = array_pad($values, count($headers), '');
            $rows[] = array_combine($headers, array_slice(array_map('strval', $values), 0, count($headers)));
        }
        return $rows;
    } finally {
        fclose($handle);
    }
}

/** @param array<string, string> $row */
function iskconNormalizeContactRow(array $row, string $source, int $sourceRow): array
{
    $firstName = iskconContactValue($row, ['First Name', 'FirstName', 'Given Name', 'First']);
    $lastName = iskconContactValue($row, ['Last Name', 'LastName', 'Family Name', 'Surname', 'Last']);
    if ($firstName === '' || $lastName === '') {
        [$parsedFirst, $parsedLast] = iskconSplitContactName(
            iskconContactValue($row, ['Full Name', 'Name', 'Contact Name', 'Display Name'])
        );
        $firstName = $firstName !== '' ? $firstName : $parsedFirst;
        $lastName = $lastName !== '' ? $lastName : $parsedLast;
    }

    $issues = [];
    $rawEmail = iskconContactValue($row, ['Email', 'E-mail', 'Email Address', 'Primary Email']);
    $email = iskconNormalizeEmail($rawEmail);
    if ($email === null) {
        $issues[] = 'invalid_email';
        $email = '';
    }

    $rawPhone = iskconContactValue($row, [
        'Mobile Phone', 'Mobile', 'Cell Phone', 'Phone', 'Phone Number', 'WhatsApp Number', 'Whatsapp Phone',
    ]);
    $mobile = iskconNormalizePhone($rawPhone);
    if ($mobile === null) {
        $issues[] = 'invalid_mobile_phone';
        $mobile = '';
    }

    $emailConsentRaw = iskconContactValue($row, [
        'Email Consent', 'Email Opt In', 'Email Opt-In', 'Email Subscription Status', 'Subscription Status',
    ]);
    $whatsAppConsentRaw = iskconContactValue($row, [
        'WhatsApp Consent', 'Whatsapp Opt In', 'WhatsApp Opt-In', 'Messaging Consent',
    ]);
    $genericConsent = iskconContactValue($row, ['Consent', 'Opt In', 'Opt-In', 'Status']);

    if ($source === 'email-list' && $emailConsentRaw === '') {
        $emailConsentRaw = $genericConsent;
    } elseif ($source === 'whatsapp' && $whatsAppConsentRaw === '') {
        $whatsAppConsentRaw = $genericConsent;
    } elseif ($source === 'google-sheets' && $genericConsent !== '' && $emailConsentRaw === '' && $whatsAppConsentRaw === '') {
        $issues[] = 'ambiguous_consent_column';
    }

    $emailConsent = iskconNormalizeConsent($emailConsentRaw);
    $whatsAppConsent = iskconNormalizeConsent($whatsAppConsentRaw);
    if ($emailConsentRaw !== '' && $emailConsent === 'unknown') {
        $issues[] = 'unrecognized_email_consent';
    }
    if ($whatsAppConsentRaw !== '' && $whatsAppConsent === 'unknown') {
        $issues[] = 'unrecognized_whatsapp_consent';
    }

    $contact = [
        'firstName' => $firstName,
        'lastName' => $lastName,
        'email' => $email,
        'mobile' => $mobile,
        'address1' => iskconContactValue($row, ['Address 1', 'Address1', 'Address', 'Street Address', 'Street']),
        'address2' => iskconContactValue($row, ['Address 2', 'Address2', 'Apartment', 'Unit']),
        'city' => iskconContactValue($row, ['City', 'Town']),
        'state' => strtoupper(iskconContactValue($row, ['State', 'Province', 'Region'])),
        'zip' => iskconContactValue($row, ['Zip', 'Zip Code', 'Postal Code', 'Postcode']),
        'country' => strtoupper(iskconContactValue($row, ['Country'])) ?: 'US',
        'classification' => 'Guest',
        'familyRole' => '',
        'emailConsent' => $emailConsent,
        'whatsappConsent' => $whatsAppConsent,
        'sources' => [iskconSourceLabel($source)],
        'sourceRows' => [iskconSourceLabel($source) . ':' . $sourceRow],
        'issues' => $issues,
    ];

    $limits = [
        'firstName' => 50,
        'lastName' => 50,
        'email' => 50,
        'mobile' => 30,
        'address1' => 50,
        'address2' => 50,
        'city' => 50,
        'state' => 50,
        'zip' => 50,
        'country' => 50,
    ];
    foreach ($limits as $field => $limit) {
        if (mb_strlen((string) $contact[$field]) > $limit) {
            $contact['issues'][] = "{$field}_too_long";
        }
    }

    return $contact;
}

/** @return array{value: string, conflict: bool} */
function iskconMergeConsent(string $existing, string $incoming): array
{
    if ($existing === $incoming || $incoming === 'unknown') {
        return ['value' => $existing, 'conflict' => false];
    }
    if ($existing === 'unknown') {
        return ['value' => $incoming, 'conflict' => false];
    }
    return ['value' => 'declined', 'conflict' => true];
}

function iskconMergeContacts(array $existing, array $incoming): array
{
    foreach (['firstName', 'lastName', 'email', 'mobile', 'address1', 'address2', 'city', 'state', 'zip', 'country'] as $field) {
        if ($existing[$field] === '' && $incoming[$field] !== '') {
            $existing[$field] = $incoming[$field];
        } elseif ($existing[$field] !== '' && $incoming[$field] !== '' && strcasecmp($existing[$field], $incoming[$field]) !== 0) {
            $existing['issues'][] = "conflicting_{$field}";
        }
    }

    foreach (['emailConsent' => 'email', 'whatsappConsent' => 'whatsapp'] as $field => $label) {
        $merged = iskconMergeConsent($existing[$field], $incoming[$field]);
        $existing[$field] = $merged['value'];
        if ($merged['conflict']) {
            $existing['issues'][] = "conflicting_{$label}_consent";
        }
    }

    $existing['sources'] = array_values(array_unique(array_merge($existing['sources'], $incoming['sources'])));
    $existing['sourceRows'] = array_values(array_unique(array_merge($existing['sourceRows'], $incoming['sourceRows'])));
    $existing['issues'] = array_values(array_unique(array_merge($existing['issues'], $incoming['issues'])));
    return $existing;
}

function iskconContactIdentityKey(string $value): string
{
    return strtolower(trim($value));
}

function iskconAddConsentReviewIssues(array $contact): array
{
    if ($contact['email'] !== '' && $contact['emailConsent'] !== 'confirmed') {
        $contact['issues'][] = $contact['emailConsent'] === 'declined'
            ? 'email_consent_declined'
            : 'email_consent_unknown';
    }
    if (in_array('WhatsApp', $contact['sources'], true) && $contact['mobile'] !== '' && $contact['whatsappConsent'] !== 'confirmed') {
        $contact['issues'][] = $contact['whatsappConsent'] === 'declined'
            ? 'whatsapp_consent_declined'
            : 'whatsapp_consent_unknown';
    }
    $contact['issues'] = array_values(array_unique($contact['issues']));
    return $contact;
}

function iskconContactStatus(array $contact): string
{
    $blocking = ['identity_conflict', 'missing_first_name', 'missing_last_name', 'missing_contact_method'];
    foreach ($contact['issues'] as $issue) {
        if (in_array($issue, $blocking, true) || str_ends_with($issue, '_too_long')) {
            return 'hold';
        }
    }
    return $contact['issues'] === [] ? 'ready' : 'review';
}

/**
 * @param array<int, array{source: string, path: string}> $inputs
 * @return array{staged: array<int, array<string, string>>, review: array<int, array<string, string>>, summary: array<string, int>}
 */
function iskconStageContacts(array $inputs): array
{
    $contacts = [];
    $heldConflicts = [];
    $emailIndex = [];
    $phoneIndex = [];
    $inputRows = 0;
    $duplicatesMerged = 0;

    foreach ($inputs as $input) {
        $rows = iskconReadContactCsv($input['path']);
        foreach ($rows as $offset => $row) {
            $inputRows++;
            $contact = iskconNormalizeContactRow($row, $input['source'], $offset + 2);
            if ($contact['firstName'] === '') {
                $contact['issues'][] = 'missing_first_name';
            }
            if ($contact['lastName'] === '') {
                $contact['issues'][] = 'missing_last_name';
            }
            if ($contact['email'] === '' && $contact['mobile'] === '') {
                $contact['issues'][] = 'missing_contact_method';
            }

            $matches = [];
            if ($contact['email'] !== '') {
                $emailKey = iskconContactIdentityKey($contact['email']);
                if (isset($emailIndex[$emailKey])) {
                    $matches[] = $emailIndex[$emailKey];
                }
            }
            if ($contact['mobile'] !== '') {
                $phoneKey = iskconContactIdentityKey($contact['mobile']);
                if (isset($phoneIndex[$phoneKey])) {
                    $matches[] = $phoneIndex[$phoneKey];
                }
            }
            $matches = array_values(array_unique($matches));

            if (count($matches) > 1) {
                $contact['issues'][] = 'identity_conflict';
                $heldConflicts[] = $contact;
                continue;
            }

            if (count($matches) === 1) {
                $index = $matches[0];
                $contacts[$index] = iskconMergeContacts($contacts[$index], $contact);
                $duplicatesMerged++;
            } else {
                $index = count($contacts);
                $contacts[] = $contact;
            }

            if ($contacts[$index]['email'] !== '') {
                $emailIndex[iskconContactIdentityKey($contacts[$index]['email'])] = $index;
            }
            if ($contacts[$index]['mobile'] !== '') {
                $phoneIndex[iskconContactIdentityKey($contacts[$index]['mobile'])] = $index;
            }
        }
    }

    $nameIndex = [];
    foreach ($contacts as $index => $contact) {
        $nameKey = strtolower($contact['firstName'] . '|' . $contact['lastName']);
        if ($contact['firstName'] === '' || $contact['lastName'] === '') {
            continue;
        }
        $nameIndex[$nameKey][] = $index;
    }
    foreach ($nameIndex as $indexes) {
        if (count($indexes) < 2) {
            continue;
        }
        foreach ($indexes as $index) {
            $contacts[$index]['issues'][] = 'possible_duplicate_name';
        }
    }

    $stagedRows = [];
    $reviewRows = [];
    $counts = ['ready' => 0, 'review' => 0, 'hold' => 0];

    foreach (array_merge($contacts, $heldConflicts) as $contact) {
        $contact = iskconAddConsentReviewIssues($contact);
        $status = iskconContactStatus($contact);
        $counts[$status]++;

        $sources = implode('; ', $contact['sources']);
        $reviewRows[] = [
            'Status' => $status,
            'Issues' => implode('; ', array_unique($contact['issues'])),
            'Sources' => $sources,
            'Source Rows' => implode('; ', $contact['sourceRows']),
            'FirstName' => $contact['firstName'],
            'LastName' => $contact['lastName'],
            'Email' => $contact['email'],
            'MobilePhone' => $contact['mobile'],
            'Email Consent' => ucfirst($contact['emailConsent']),
            'WhatsApp Consent' => ucfirst($contact['whatsappConsent']),
            'City' => $contact['city'],
            'State' => $contact['state'],
        ];

        if ($status !== 'hold') {
            $stagedRows[] = [
                'FamilyID' => '',
                'FirstName' => $contact['firstName'],
                'LastName' => $contact['lastName'],
                'Email' => $contact['email'],
                'MobilePhone' => $contact['mobile'],
                'Address1' => $contact['address1'],
                'Address2' => $contact['address2'],
                'City' => $contact['city'],
                'State' => $contact['state'],
                'Zip' => $contact['zip'],
                'Country' => $contact['country'],
                'Classification' => $contact['classification'],
                'FamilyRole' => $contact['familyRole'],
                'Contact Source (Person Custom)' => mb_substr($sources, 0, 100),
                'Email Consent (Person Custom)' => ucfirst($contact['emailConsent']),
                'WhatsApp Consent (Person Custom)' => ucfirst($contact['whatsappConsent']),
                'Email OK (Person Property)' => $contact['emailConsent'] === 'confirmed' ? 'Yes' : '',
                'Text OK (Person Property)' => $contact['whatsappConsent'] === 'confirmed' ? 'Yes' : '',
            ];
        }
    }

    return [
        'staged' => $stagedRows,
        'review' => $reviewRows,
        'summary' => [
            'inputRows' => $inputRows,
            'uniqueContacts' => count($contacts) + count($heldConflicts),
            'duplicatesMerged' => $duplicatesMerged,
            'stagedForImport' => count($stagedRows),
            'ready' => $counts['ready'],
            'review' => $counts['review'],
            'hold' => $counts['hold'],
        ],
    ];
}

function iskconSafeCsvValue(string $value): string
{
    if ($value !== '' && in_array($value[0], ['=', '-', '+', '@'], true)) {
        return "\t" . $value;
    }
    return $value;
}

/** @param array<int, array<string, string>> $rows */
function iskconWriteContactCsv(string $path, array $headers, array $rows): void
{
    $directory = dirname($path);
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException("Unable to create private contact directory: {$directory}");
    }
    chmod($directory, 0700);

    $handle = fopen($path, 'wb');
    if ($handle === false) {
        throw new RuntimeException("Unable to write contact output: {$path}");
    }
    try {
        fputcsv($handle, $headers, ',', '"', '');
        foreach ($rows as $row) {
            $values = array_map(
                fn (string $header): string => iskconSafeCsvValue((string) ($row[$header] ?? '')),
                $headers
            );
            fputcsv($handle, $values, ',', '"', '');
        }
    } finally {
        fclose($handle);
    }
    chmod($path, 0600);
}

function iskconContactMain(array $argv): int
{
    try {
        $arguments = iskconParseContactArguments($argv);
        $projectRoot = dirname(__DIR__);
        $inputs = array_map(
            fn (array $input): array => [
                'source' => $input['source'],
                'path' => iskconAssertPrivateContactPath($input['path'], $projectRoot, true),
            ],
            $arguments['inputs']
        );
        $outputPath = iskconAssertPrivateContactPath($arguments['output'], $projectRoot, false);
        $reviewPath = iskconAssertPrivateContactPath($arguments['review'], $projectRoot, false);
        $summaryPath = iskconAssertPrivateContactPath($arguments['summary'], $projectRoot, false);

        $result = iskconStageContacts($inputs);
        iskconWriteContactCsv($outputPath, ISKCON_IMPORT_HEADERS, $result['staged']);
        iskconWriteContactCsv($reviewPath, ISKCON_REVIEW_HEADERS, $result['review']);

        $summaryDirectory = dirname($summaryPath);
        if (!is_dir($summaryDirectory) && !mkdir($summaryDirectory, 0700, true) && !is_dir($summaryDirectory)) {
            throw new RuntimeException("Unable to create summary directory: {$summaryDirectory}");
        }
        file_put_contents(
            $summaryPath,
            json_encode($result['summary'], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n",
            LOCK_EX
        );
        chmod($summaryPath, 0600);

        echo json_encode($result['summary'], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
        echo "Staged CSV: {$arguments['output']}\n";
        echo "Review CSV: {$arguments['review']}\n";
        return 0;
    } catch (Throwable $error) {
        fwrite(STDERR, 'Contact staging failed: ' . $error->getMessage() . "\n");
        return 1;
    }
}

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    exit(iskconContactMain($argv));
}
