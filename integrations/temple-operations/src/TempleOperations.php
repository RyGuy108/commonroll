<?php

declare(strict_types=1);

namespace Iskcon\TempleOperations;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use RuntimeException;

const OPERATIONS_SCHEMA_VERSION = 1;
const ACCESS_ISSUER = 'iskcon-round-rock-crm';
const ACCESS_AUDIENCE = 'iskcon-temple-operations';
const STAFF_ROLES = ['admin', 'programs', 'volunteers', 'care', 'finance', 'publisher'];
const PUBLIC_KINDS = ['registration', 'volunteer_signup', 'inquiry', 'pledge'];

final class OperationsValidationException extends RuntimeException
{
    /** @param array<string, string> $errors */
    public function __construct(public readonly array $errors)
    {
        parent::__construct('The submitted temple-operations record is invalid.');
    }
}

final class OperationsAuthenticationException extends RuntimeException
{
}

/** @return array<string, array<string, mixed>> */
function recordDefinitions(): array
{
    return [
        'event' => [
            'label' => 'Festival or event',
            'plural' => 'Festivals and events',
            'role' => 'programs',
            'statuses' => ['draft', 'published', 'completed', 'cancelled'],
            'fields' => [
                'title' => field('Title', 'text', true, 120),
                'summary' => field('Public description', 'textarea', true, 1200),
                'startAt' => field('Starts', 'datetime', true),
                'endAt' => field('Ends', 'datetime', true),
                'location' => field('Location', 'text', true, 160),
                'recurrence' => field('Recurrence', 'text', false, 120),
                'capacity' => field('Capacity', 'integer', false, 0, [], 0, 10000),
                'parkingNotes' => field('Parking and shuttle notes', 'textarea', false, 800),
                'prasadamPlan' => field('Prasadam plan or serving count', 'textarea', false, 500),
                'status' => field('Publishing status', 'select', true, 0, ['draft', 'published', 'completed', 'cancelled']),
            ],
        ],
        'program' => [
            'label' => 'Class or program',
            'plural' => 'Classes and programs',
            'role' => 'programs',
            'statuses' => ['draft', 'published', 'closed', 'completed'],
            'fields' => [
                'title' => field('Program name', 'text', true, 120),
                'summary' => field('Public description', 'textarea', true, 1200),
                'learningTrack' => field('Learning track', 'select', true, 0, ['general', 'gopal-vidya', 'govinda-vidya', 'gauranga-vidya']),
                'ageRange' => field('Age or placement guidance', 'text', false, 120),
                'term' => field('Term', 'text', false, 100),
                'schedule' => field('Schedule', 'text', true, 180),
                'location' => field('Location', 'text', true, 160),
                'instructor' => field('Teacher or coordinator', 'text', false, 120),
                'resourceUrl' => field('Approved resource page', 'url', false, 500),
                'capacity' => field('Capacity', 'integer', false, 0, [], 0, 2000),
                'waitlistEnabled' => field('Enable a waitlist', 'checkbox'),
                'status' => field('Publishing status', 'select', true, 0, ['draft', 'published', 'closed', 'completed']),
            ],
        ],
        'class_update' => [
            'label' => 'Member class update',
            'plural' => 'Member class updates',
            'role' => 'programs',
            'statuses' => ['draft', 'published', 'archived'],
            'fields' => [
                'programId' => field('Program record ID', 'text', true, 36),
                'programTitle' => field('Program name', 'text', true, 120),
                'title' => field('Update title', 'text', true, 140),
                'summary' => field('Message for enrolled members', 'textarea', true, 2000),
                'updateType' => field('Update type', 'select', true, 0, ['announcement', 'assignment', 'resource', 'schedule', 'cancellation']),
                'dueOn' => field('Optional due date', 'date'),
                'resourceUrl' => field('Optional resource link', 'url', false, 500),
                'status' => field('Member publishing status', 'select', true, 0, ['draft', 'published', 'archived']),
            ],
        ],
        'volunteer_shift' => [
            'label' => 'Seva shift',
            'plural' => 'Seva opportunities',
            'role' => 'volunteers',
            'statuses' => ['draft', 'open', 'full', 'completed', 'cancelled'],
            'fields' => [
                'title' => field('Seva role', 'text', true, 120),
                'eventName' => field('Festival or activity', 'text', false, 120),
                'startAt' => field('Starts', 'datetime', true),
                'endAt' => field('Ends', 'datetime', true),
                'location' => field('Location', 'text', true, 160),
                'skill' => field('Requested skill or team', 'text', false, 120),
                'capacity' => field('Volunteers needed', 'integer', true, 0, [], 1, 1000),
                'status' => field('Signup status', 'select', true, 0, ['draft', 'open', 'full', 'completed', 'cancelled']),
            ],
        ],
        'inquiry' => [
            'label' => 'Devotee or visitor inquiry',
            'plural' => 'Inquiries and follow-up',
            'role' => 'care',
            'statuses' => ['new', 'assigned', 'waiting', 'closed'],
            'fields' => [
                'name' => field('Name', 'text', true, 120),
                'email' => field('Email', 'email', false, 254),
                'phone' => field('Phone', 'text', false, 40),
                'category' => field('Topic', 'select', true, 0, ['general', 'visit', 'class', 'festival', 'seva', 'donation', 'devotee-care']),
                'subject' => field('Subject', 'text', true, 160),
                'message' => field('Message', 'textarea', true, 2000),
                'assignee' => field('Assigned nominee', 'text', false, 120),
                'followUpOn' => field('Follow-up date', 'date'),
                'privateNotes' => field('Private follow-up notes', 'textarea', false, 2000),
                'status' => field('Status', 'select', true, 0, ['new', 'assigned', 'waiting', 'closed']),
            ],
        ],
        'fundraising_campaign' => [
            'label' => 'Seva campaign',
            'plural' => 'Seva and fundraising',
            'role' => 'finance',
            'statuses' => ['draft', 'published', 'completed', 'closed'],
            'fields' => [
                'title' => field('Campaign name', 'text', true, 120),
                'summary' => field('Public description', 'textarea', true, 1200),
                'goal' => field('Goal amount', 'number', false, 0, [], 0, 100000000),
                'currency' => field('Currency', 'select', true, 0, ['USD']),
                'allowedMethods' => field('Accepted methods', 'text', true, 180),
                'donorWallThreshold' => field('Donor-wall threshold', 'number', false, 0, [], 0, 100000000),
                'status' => field('Publishing status', 'select', true, 0, ['draft', 'published', 'completed', 'closed']),
            ],
        ],
        'site_content' => [
            'label' => 'Website update',
            'plural' => 'Website publishing queue',
            'role' => 'publisher',
            'statuses' => ['draft', 'published', 'archived'],
            'fields' => [
                'title' => field('Headline', 'text', true, 140),
                'summary' => field('Approved website copy', 'textarea', true, 2000),
                'contentType' => field('Update type', 'select', true, 0, ['announcement', 'schedule', 'festival', 'construction', 'class']),
                'linkUrl' => field('Optional link', 'url', false, 500),
                'publishStart' => field('Publish from', 'date'),
                'publishEnd' => field('Remove after', 'date'),
                'status' => field('Publishing status', 'select', true, 0, ['draft', 'published', 'archived']),
            ],
        ],
        'registration' => [
            'label' => 'Program registration',
            'plural' => 'Registrations and attendance',
            'role' => 'programs',
            'statuses' => ['submitted', 'waitlisted', 'enrolled', 'checked_in', 'attended', 'cancelled'],
            'fields' => [
                'offeringId' => field('Program or event ID', 'text', true, 36),
                'offeringTitle' => field('Program or event', 'text', true, 120),
                'participantName' => field('Participant name', 'text', true, 120),
                'birthDate' => field('Birth date', 'date'),
                'guardianName' => field('Parent or guardian', 'text', false, 120),
                'email' => field('Email', 'email', true, 254),
                'phone' => field('Phone', 'text', true, 40),
                'emergencyContact' => field('Emergency contact', 'text', true, 180),
                'allergies' => field('Allergies or accessibility needs', 'textarea', false, 600),
                'pickupAuthorized' => field('Authorized pickup people', 'textarea', false, 600),
                'waiverAccepted' => field('Waiver acknowledged', 'checkbox', true),
                'photoConsent' => field('Photo consent', 'checkbox'),
                'crmPersonId' => field('Linked CRM person ID', 'integer', false, 0, [], 1, 2000000000),
                'status' => field('Status', 'select', true, 0, ['submitted', 'waitlisted', 'enrolled', 'checked_in', 'attended', 'cancelled']),
            ],
        ],
        'family_link_request' => [
            'label' => 'Member household request',
            'plural' => 'Member household requests',
            'role' => 'care',
            'statuses' => ['pending_member', 'pending_staff', 'approved', 'declined_by_member', 'rejected', 'cancelled'],
            'fields' => [
                'requesterCrmPersonId' => field('Requesting CRM person ID', 'integer', true, 0, [], 1, 2000000000),
                'requesterName' => field('Requesting member', 'text', true, 120),
                'requesterEmail' => field('Requesting member email', 'email', true, 254),
                'inviteeEmail' => field('Invited member email', 'email', true, 254),
                'inviteeCrmPersonId' => field('Invited CRM person ID', 'integer', false, 0, [], 1, 2000000000),
                'inviteeName' => field('Invited member', 'text', false, 120),
                'relationship' => field('Relationship', 'select', true, 0, ['spouse', 'parent', 'adult-child', 'sibling', 'guardian', 'other']),
                'note' => field('Optional note to the invited member', 'textarea', false, 500),
                'adultAccountConfirmed' => field('Both people use their own adult member accounts', 'checkbox', true),
                'respondedAt' => field('Member response time', 'text', false, 40),
                'staffNotes' => field('Private staff review notes', 'textarea', false, 1000),
                'status' => field('Review status', 'select', true, 0, ['pending_member', 'pending_staff', 'approved', 'declined_by_member', 'rejected', 'cancelled']),
            ],
        ],
        'member_preference' => [
            'label' => 'Member app preference',
            'plural' => 'Member app preferences',
            'role' => 'care',
            'statuses' => ['active'],
            'fields' => [
                'crmPersonId' => field('CRM person ID', 'integer', true, 0, [], 1, 2000000000),
                'classReminders' => field('Class update reminders', 'checkbox'),
                'eventReminders' => field('Event reminders', 'checkbox'),
                'sevaReminders' => field('Seva reminders', 'checkbox'),
                'householdUpdates' => field('Household request updates', 'checkbox'),
                'status' => field('Status', 'select', true, 0, ['active']),
            ],
        ],
        'member_service_request' => [
            'label' => 'Member privacy or account request',
            'plural' => 'Member privacy and account requests',
            'role' => 'care',
            'statuses' => ['submitted', 'in_review', 'completed', 'declined'],
            'fields' => [
                'crmPersonId' => field('CRM person ID', 'integer', true, 0, [], 1, 2000000000),
                'memberName' => field('Member name', 'text', true, 120),
                'memberEmail' => field('Member email', 'email', true, 254),
                'requestType' => field('Request type', 'select', true, 0, ['profile_correction', 'privacy_question', 'account_deletion']),
                'details' => field('Member-provided details', 'textarea', true, 1200),
                'privateNotes' => field('Private staff notes', 'textarea', false, 2000),
                'status' => field('Status', 'select', true, 0, ['submitted', 'in_review', 'completed', 'declined']),
            ],
        ],
        'volunteer_signup' => [
            'label' => 'Seva signup',
            'plural' => 'Seva assignments and hours',
            'role' => 'volunteers',
            'statuses' => ['requested', 'assigned', 'checked_in', 'completed', 'cancelled'],
            'fields' => [
                'shiftId' => field('Seva shift ID', 'text', true, 36),
                'shiftTitle' => field('Seva shift', 'text', true, 120),
                'name' => field('Volunteer name', 'text', true, 120),
                'email' => field('Email', 'email', true, 254),
                'phone' => field('Phone', 'text', true, 40),
                'skills' => field('Skills or notes', 'textarea', false, 600),
                'hours' => field('Hours served', 'number', false, 0, [], 0, 1000),
                'crmPersonId' => field('Linked CRM person ID', 'integer', false, 0, [], 1, 2000000000),
                'status' => field('Status', 'select', true, 0, ['requested', 'assigned', 'checked_in', 'completed', 'cancelled']),
            ],
        ],
        'pledge' => [
            'label' => 'Seva pledge or contribution',
            'plural' => 'Pledges and contribution records',
            'role' => 'finance',
            'statuses' => ['pledged', 'received', 'receipted', 'cancelled'],
            'fields' => [
                'campaignId' => field('Campaign ID', 'text', true, 36),
                'campaignTitle' => field('Campaign', 'text', true, 120),
                'name' => field('Contributor name', 'text', true, 120),
                'email' => field('Email', 'email', true, 254),
                'amount' => field('Amount', 'number', true, 0, [], 0.01, 100000000),
                'currency' => field('Currency', 'select', true, 0, ['USD']),
                'paymentMethod' => field('Method', 'select', true, 0, ['PayPal', 'Zelle', 'Venmo', 'Check', 'Corporate match', 'Other']),
                'corporateMatch' => field('Corporate match requested', 'checkbox'),
                'donorWallConsent' => field('Display on donor wall', 'checkbox'),
                'receiptReference' => field('Receipt or reference', 'text', false, 120),
                'crmPersonId' => field('Linked CRM person ID', 'integer', false, 0, [], 1, 2000000000),
                'status' => field('Status', 'select', true, 0, ['pledged', 'received', 'receipted', 'cancelled']),
            ],
        ],
    ];
}

/** @param string[] $options
 *  @return array<string, mixed>
 */
function field(
    string $label,
    string $type,
    bool $required = false,
    int $maxLength = 0,
    array $options = [],
    float $minimum = 0,
    float $maximum = 0
): array {
    return compact('label', 'type', 'required', 'maxLength', 'options', 'minimum', 'maximum');
}

function cleanText(mixed $value, int $maxLength): string
{
    $text = trim(preg_replace('/\s+/u', ' ', strip_tags(is_scalar($value) ? (string) $value : '')) ?? '');
    return truncateUtf8($text, $maxLength);
}

function cleanMultilineText(mixed $value, int $maxLength): string
{
    $text = str_replace(["\r\n", "\r"], "\n", strip_tags(is_scalar($value) ? (string) $value : ''));
    $text = trim(preg_replace('/[ \t]+/u', ' ', $text) ?? '');
    return truncateUtf8($text, $maxLength);
}

function truncateUtf8(string $value, int $maximumCharacters): string
{
    if ($maximumCharacters < 1 || preg_match_all('/./us', $value, $characters) === false) {
        return '';
    }
    return implode('', array_slice($characters[0], 0, $maximumCharacters));
}

function normalizeEmail(mixed $value): ?string
{
    $email = strtolower(trim(is_scalar($value) ? (string) $value : ''));
    if ($email === '') {
        return '';
    }
    return filter_var($email, FILTER_VALIDATE_EMAIL) === false ? null : $email;
}

function uuidV4(): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    $hex = bin2hex($bytes);
    return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
        . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
}

/** @param array<string, mixed> $input
 *  @return array<string, mixed>
 */
function buildRecord(
    string $kind,
    array $input,
    string $actorId,
    string $source = 'staff',
    ?DateTimeImmutable $now = null,
    ?callable $idFactory = null
): array {
    $definitions = recordDefinitions();
    if (!isset($definitions[$kind])) {
        throw new OperationsValidationException(['kind' => 'Choose a supported record type.']);
    }
    if ($kind === 'program') {
        $input += [
            'learningTrack' => 'general',
            'instructor' => '',
            'resourceUrl' => '',
        ];
    }
    $data = [];
    $errors = [];
    foreach ($definitions[$kind]['fields'] as $key => $schema) {
        $value = $input[$key] ?? null;
        $type = (string) $schema['type'];
        $required = (bool) $schema['required'];
        if ($type === 'checkbox') {
            $data[$key] = in_array($value, [true, 1, '1', 'yes', 'on'], true);
            if ($required && !$data[$key]) {
                $errors[$key] = $schema['label'] . ' is required.';
            }
            continue;
        }
        if ($type === 'integer' || $type === 'number') {
            if ($value === null || $value === '') {
                $data[$key] = null;
                if ($required) {
                    $errors[$key] = $schema['label'] . ' is required.';
                }
                continue;
            }
            $valid = $type === 'integer'
                ? filter_var($value, FILTER_VALIDATE_INT)
                : filter_var($value, FILTER_VALIDATE_FLOAT);
            if ($valid === false) {
                $errors[$key] = $schema['label'] . ' must be a number.';
                continue;
            }
            $number = $type === 'integer' ? (int) $valid : round((float) $valid, 2);
            if ($number < (float) $schema['minimum'] || ((float) $schema['maximum'] > 0 && $number > (float) $schema['maximum'])) {
                $errors[$key] = $schema['label'] . ' is outside the allowed range.';
                continue;
            }
            $data[$key] = $number;
            continue;
        }
        $maximum = (int) ($schema['maxLength'] ?: 500);
        $clean = $type === 'textarea' ? cleanMultilineText($value, $maximum) : cleanText($value, $maximum);
        if ($type === 'email') {
            $email = normalizeEmail($value);
            if ($email === null) {
                $errors[$key] = $schema['label'] . ' is not valid.';
                continue;
            }
            $clean = $email;
        } elseif ($type === 'url' && $clean !== '') {
            $parts = parse_url($clean);
            if (
                filter_var($clean, FILTER_VALIDATE_URL) === false
                || !is_array($parts)
                || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
                || isset($parts['user'])
                || isset($parts['pass'])
            ) {
                $errors[$key] = $schema['label'] . ' must be a safe web address.';
                continue;
            }
        } elseif ($type === 'select' && !in_array($clean, $schema['options'], true)) {
            $errors[$key] = 'Choose a valid ' . strtolower((string) $schema['label']) . '.';
            continue;
        } elseif ($type === 'date' && $clean !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $clean) !== 1) {
            $errors[$key] = $schema['label'] . ' must be a date.';
            continue;
        } elseif ($type === 'datetime' && $clean !== '') {
            $parsed = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $clean, new DateTimeZone('America/Chicago'));
            if (!$parsed || $parsed->format('Y-m-d\TH:i') !== $clean) {
                $errors[$key] = $schema['label'] . ' must include a valid date and time.';
                continue;
            }
        }
        if ($required && $clean === '') {
            $errors[$key] = $schema['label'] . ' is required.';
        }
        $data[$key] = $clean;
    }
    if (in_array($kind, ['inquiry'], true) && ($data['email'] ?? '') === '' && ($data['phone'] ?? '') === '') {
        $errors['contact'] = 'Provide an email address or phone number.';
    }
    if ($kind === 'family_link_request') {
        if (($data['requesterEmail'] ?? '') === ($data['inviteeEmail'] ?? '')) {
            $errors['inviteeEmail'] = 'Invite another adult member account, not your own account.';
        }
        if (
            ($data['inviteeCrmPersonId'] ?? null) !== null
            && ($data['inviteeCrmPersonId'] ?? null) === ($data['requesterCrmPersonId'] ?? null)
        ) {
            $errors['inviteeCrmPersonId'] = 'A member cannot link their account to itself.';
        }
    }
    if (isset($data['startAt'], $data['endAt']) && $data['startAt'] !== '' && $data['endAt'] !== '') {
        if (strtotime((string) $data['endAt']) <= strtotime((string) $data['startAt'])) {
            $errors['endAt'] = 'The end must be after the start.';
        }
    }
    if ($errors !== []) {
        throw new OperationsValidationException($errors);
    }

    $timestamp = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM);
    return [
        'schemaVersion' => OPERATIONS_SCHEMA_VERSION,
        'id' => ($idFactory ?? static fn (): string => uuidV4())(),
        'kind' => $kind,
        'revision' => 1,
        'createdAt' => $timestamp,
        'updatedAt' => $timestamp,
        'createdBy' => $actorId,
        'updatedBy' => $actorId,
        'source' => $source,
        'data' => $data,
    ];
}

/** @param array<string, mixed> $record
 *  @param array<string, mixed> $changes
 *  @return array<string, mixed>
 */
function updateRecord(array $record, array $changes, string $actorId, ?DateTimeImmutable $now = null): array
{
    $kind = (string) ($record['kind'] ?? '');
    $definitions = recordDefinitions();
    if (!isset($definitions[$kind]) || !is_array($record['data'] ?? null)) {
        throw new OperationsValidationException(['record' => 'The selected record is invalid.']);
    }
    if ($kind === 'family_link_request') {
        $currentStatus = (string) ($record['data']['status'] ?? '');
        $nextStatus = cleanText($changes['status'] ?? '', 40);
        if ($currentStatus !== 'pending_staff' || !in_array($nextStatus, ['approved', 'rejected'], true)) {
            throw new OperationsValidationException([
                'status' => 'Staff may approve or reject only after the invited member has accepted.',
            ]);
        }
        if ((int) ($record['data']['inviteeCrmPersonId'] ?? 0) < 1) {
            throw new OperationsValidationException([
                'identity' => 'The invited member identity must be verified before staff approval.',
            ]);
        }
    }
    $allowedChanges = [
        'status', 'assignee', 'followUpOn', 'privateNotes', 'staffNotes', 'crmPersonId', 'hours',
        'receiptReference', 'classReminders', 'eventReminders', 'sevaReminders', 'householdUpdates',
    ];
    $merged = $record['data'];
    foreach ($allowedChanges as $key) {
        if (array_key_exists($key, $changes) && isset($definitions[$kind]['fields'][$key])) {
            $merged[$key] = $changes[$key];
        }
    }
    $rebuilt = buildRecord($kind, $merged, $actorId, (string) ($record['source'] ?? 'staff'), $now, static fn (): string => (string) $record['id']);
    $rebuilt['revision'] = (int) ($record['revision'] ?? 1) + 1;
    $rebuilt['createdAt'] = (string) $record['createdAt'];
    $rebuilt['createdBy'] = (string) $record['createdBy'];
    return $rebuilt;
}

/** @param array<string, mixed> $record
 *  @param array<string, mixed> $identity
 *  @return array<string, mixed>
 */
function respondToFamilyLinkRequest(
    array $record,
    array $identity,
    string $decision,
    ?DateTimeImmutable $now = null
): array {
    if (($record['kind'] ?? '') !== 'family_link_request' || !is_array($record['data'] ?? null)) {
        throw new OperationsValidationException(['request' => 'The household request is invalid.']);
    }
    $data = $record['data'];
    $personId = filter_var($identity['sub'] ?? null, FILTER_VALIDATE_INT);
    $email = normalizeEmail($identity['email'] ?? '');
    $name = cleanText($identity['name'] ?? '', 120);
    if (!is_int($personId) || $personId < 1 || $email === null || $email === '') {
        throw new OperationsValidationException(['identity' => 'A CRM account with a valid email is required.']);
    }
    $currentStatus = (string) ($data['status'] ?? '');
    if ($decision === 'cancel') {
        if ((int) ($data['requesterCrmPersonId'] ?? 0) !== $personId || !in_array($currentStatus, ['pending_member', 'pending_staff'], true)) {
            throw new OperationsValidationException(['request' => 'This household request cannot be cancelled by this account.']);
        }
        $data['status'] = 'cancelled';
    } else {
        if ($currentStatus !== 'pending_member' || !hash_equals((string) ($data['inviteeEmail'] ?? ''), $email)) {
            throw new OperationsValidationException(['request' => 'This invitation is not pending for your verified account email.']);
        }
        if ($personId === (int) ($data['requesterCrmPersonId'] ?? 0)) {
            throw new OperationsValidationException(['identity' => 'The requesting member cannot accept their own invitation.']);
        }
        if ($decision === 'accept') {
            $data['inviteeCrmPersonId'] = $personId;
            $data['inviteeName'] = $name;
            $data['status'] = 'pending_staff';
        } elseif ($decision === 'decline') {
            $data['inviteeCrmPersonId'] = $personId;
            $data['inviteeName'] = $name;
            $data['status'] = 'declined_by_member';
        } else {
            throw new OperationsValidationException(['decision' => 'Choose accept, decline, or cancel.']);
        }
    }
    $instant = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone('UTC'));
    $data['respondedAt'] = $instant->format(DATE_ATOM);
    $rebuilt = buildRecord(
        'family_link_request',
        $data,
        (string) $personId,
        (string) ($record['source'] ?? 'member'),
        $instant,
        static fn (): string => (string) $record['id']
    );
    $rebuilt['revision'] = (int) ($record['revision'] ?? 1) + 1;
    $rebuilt['createdAt'] = (string) $record['createdAt'];
    $rebuilt['createdBy'] = (string) $record['createdBy'];
    return $rebuilt;
}

/**
 * Build the narrow member-only API projection shared by the mobile app.
 * Staff notes and records belonging to other CRM people never enter it.
 *
 * @param array<int, array<string, mixed>> $records
 * @param array<string, mixed> $identity
 * @return array<string, mixed>
 */
function memberSnapshot(array $records, array $identity): array
{
    $personId = filter_var($identity['sub'] ?? null, FILTER_VALIDATE_INT);
    $email = normalizeEmail($identity['email'] ?? '');
    $name = cleanText($identity['name'] ?? '', 120);
    if (!is_int($personId) || $personId < 1 || $email === null || $email === '') {
        throw new OperationsValidationException(['identity' => 'A member account with a valid email is required.']);
    }

    $approvedHousehold = [];
    $incomingHousehold = [];
    $outgoingHousehold = [];
    $registeredProgramIds = [];
    $activity = [];
    $classUpdates = [];
    $serviceRequests = [];
    $preferences = [
        'classReminders' => true,
        'eventReminders' => true,
        'sevaReminders' => true,
        'householdUpdates' => true,
    ];
    $preferenceUpdatedAt = '';

    foreach ($records as $record) {
        $kind = (string) ($record['kind'] ?? '');
        $data = is_array($record['data'] ?? null) ? $record['data'] : [];
        $recordId = (string) ($record['id'] ?? '');
        $updatedAt = (string) ($record['updatedAt'] ?? '');

        if (in_array($kind, ['registration', 'volunteer_signup', 'pledge'], true)
            && (int) ($data['crmPersonId'] ?? 0) === $personId
        ) {
            $title = (string) ($data['offeringTitle'] ?? $data['shiftTitle'] ?? $data['campaignTitle'] ?? 'Temple activity');
            $item = [
                'id' => $recordId,
                'kind' => $kind,
                'title' => $title,
                'status' => (string) ($data['status'] ?? ''),
                'updatedAt' => $updatedAt,
            ];
            if ($kind === 'registration') {
                $item['offeringId'] = (string) ($data['offeringId'] ?? '');
                if (($data['status'] ?? '') !== 'cancelled' && $item['offeringId'] !== '') {
                    $registeredProgramIds[$item['offeringId']] = true;
                }
            } elseif ($kind === 'volunteer_signup') {
                $item['hours'] = (float) ($data['hours'] ?? 0);
            } else {
                $item['amount'] = (float) ($data['amount'] ?? 0);
                $item['currency'] = (string) ($data['currency'] ?? 'USD');
                $item['receiptReference'] = (string) ($data['receiptReference'] ?? '');
            }
            $activity[] = $item;
            continue;
        }

        if ($kind === 'family_link_request') {
            $requesterIsCurrent = (int) ($data['requesterCrmPersonId'] ?? 0) === $personId;
            $inviteePersonId = (int) ($data['inviteeCrmPersonId'] ?? 0);
            $inviteeIsCurrent = $inviteePersonId > 0
                ? $inviteePersonId === $personId
                : hash_equals((string) ($data['inviteeEmail'] ?? ''), $email);
            if (!$requesterIsCurrent && !$inviteeIsCurrent) {
                continue;
            }
            $status = (string) ($data['status'] ?? '');
            $relationship = (string) ($data['relationship'] ?? 'other');
            $displayRelationship = $requesterIsCurrent ? $relationship : match ($relationship) {
                'parent' => 'adult-child',
                'adult-child' => 'parent',
                default => $relationship,
            };
            if ($status === 'approved') {
                $approvedHousehold[] = [
                    'id' => $recordId,
                    'name' => $requesterIsCurrent
                        ? (string) ($data['inviteeName'] ?? 'Family member')
                        : (string) ($data['requesterName'] ?? 'Family member'),
                    'relationship' => $displayRelationship,
                    'status' => $status,
                    'updatedAt' => $updatedAt,
                ];
            } elseif ($status === 'pending_member' && !$requesterIsCurrent && $inviteeIsCurrent) {
                $incomingHousehold[] = [
                    'id' => $recordId,
                    'name' => (string) ($data['requesterName'] ?? 'A member'),
                    'relationship' => $displayRelationship,
                    'note' => (string) ($data['note'] ?? ''),
                    'status' => $status,
                    'updatedAt' => $updatedAt,
                ];
            } elseif ($requesterIsCurrent && in_array($status, ['pending_member', 'pending_staff'], true)) {
                $outgoingHousehold[] = [
                    'id' => $recordId,
                    'name' => (string) (($data['inviteeName'] ?? '') ?: 'Invited family member'),
                    'relationship' => $displayRelationship,
                    'status' => $status,
                    'updatedAt' => $updatedAt,
                ];
            }
            continue;
        }

        if ($kind === 'member_preference'
            && (int) ($data['crmPersonId'] ?? 0) === $personId
            && ($data['status'] ?? '') === 'active'
            && $updatedAt >= $preferenceUpdatedAt
        ) {
            foreach (array_keys($preferences) as $preference) {
                $preferences[$preference] = (bool) ($data[$preference] ?? false);
            }
            $preferenceUpdatedAt = $updatedAt;
            continue;
        }

        if ($kind === 'member_service_request' && (int) ($data['crmPersonId'] ?? 0) === $personId) {
            $serviceRequests[] = [
                'id' => $recordId,
                'requestType' => (string) ($data['requestType'] ?? ''),
                'status' => (string) ($data['status'] ?? ''),
                'updatedAt' => $updatedAt,
            ];
        }
    }

    foreach ($records as $record) {
        $data = is_array($record['data'] ?? null) ? $record['data'] : [];
        if (($record['kind'] ?? '') !== 'class_update'
            || ($data['status'] ?? '') !== 'published'
            || !isset($registeredProgramIds[(string) ($data['programId'] ?? '')])
        ) {
            continue;
        }
        $classUpdates[] = [
            'id' => (string) ($record['id'] ?? ''),
            'programId' => (string) ($data['programId'] ?? ''),
            'programTitle' => (string) ($data['programTitle'] ?? ''),
            'title' => (string) ($data['title'] ?? ''),
            'summary' => (string) ($data['summary'] ?? ''),
            'updateType' => (string) ($data['updateType'] ?? 'announcement'),
            'dueOn' => (string) ($data['dueOn'] ?? ''),
            'resourceUrl' => (string) ($data['resourceUrl'] ?? ''),
            'updatedAt' => (string) ($record['updatedAt'] ?? ''),
        ];
    }

    $sortNewest = static fn (array $left, array $right): int => strcmp(
        (string) ($right['updatedAt'] ?? ''),
        (string) ($left['updatedAt'] ?? '')
    );
    usort($approvedHousehold, $sortNewest);
    usort($incomingHousehold, $sortNewest);
    usort($outgoingHousehold, $sortNewest);
    usort($classUpdates, $sortNewest);
    usort($activity, $sortNewest);
    usort($serviceRequests, $sortNewest);

    return [
        'schemaVersion' => 1,
        'member' => ['crmPersonId' => $personId, 'name' => $name, 'email' => $email],
        'household' => [
            'approved' => $approvedHousehold,
            'incoming' => $incomingHousehold,
            'outgoing' => $outgoingHousehold,
        ],
        'classUpdates' => $classUpdates,
        'activity' => $activity,
        'preferences' => $preferences,
        'serviceRequests' => $serviceRequests,
    ];
}

final class JsonlOperationsStore
{
    public function __construct(private readonly string $path)
    {
    }

    /** @param array<string, mixed> $record
     *  @return array<string, mixed>
     */
    public function save(array $record, string $action): array
    {
        if (!in_array($action, ['created', 'updated'], true)) {
            throw new RuntimeException('Unsupported temple-operations audit action.');
        }
        $this->prepareDirectory();
        $handle = fopen($this->path, 'c+b');
        if ($handle === false) {
            throw new RuntimeException('Unable to open the private temple-operations store.');
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException('Unable to lock the private temple-operations store.');
            }
            $projection = $this->projectHandle($handle);
            $id = (string) ($record['id'] ?? '');
            if (preg_match('/^[a-f0-9-]{36}$/', $id) !== 1) {
                throw new RuntimeException('The temple-operations record ID is invalid.');
            }
            if ($action === 'created' && isset($projection[$id])) {
                throw new RuntimeException('The temple-operations record already exists.');
            }
            if ($action === 'updated' && !isset($projection[$id])) {
                throw new RuntimeException('The temple-operations record no longer exists.');
            }
            if ($action === 'created' && ($record['kind'] ?? '') === 'family_link_request') {
                $newData = is_array($record['data'] ?? null) ? $record['data'] : [];
                $newRequester = (string) ($newData['requesterEmail'] ?? '');
                $newInvitee = (string) ($newData['inviteeEmail'] ?? '');
                foreach ($projection as $existing) {
                    if (($existing['kind'] ?? '') !== 'family_link_request' || !is_array($existing['data'] ?? null)) {
                        continue;
                    }
                    $existingData = $existing['data'];
                    $samePair = (
                        ($existingData['requesterEmail'] ?? '') === $newRequester
                        && ($existingData['inviteeEmail'] ?? '') === $newInvitee
                    ) || (
                        ($existingData['requesterEmail'] ?? '') === $newInvitee
                        && ($existingData['inviteeEmail'] ?? '') === $newRequester
                    );
                    if ($samePair && in_array($existingData['status'] ?? '', ['pending_member', 'pending_staff', 'approved'], true)) {
                        throw new OperationsValidationException(['duplicate' => 'An active or approved household request already exists between these accounts.']);
                    }
                }
            }
            if ($action === 'created' && ($record['kind'] ?? '') === 'member_preference') {
                $newPersonId = (int) ($record['data']['crmPersonId'] ?? 0);
                foreach ($projection as $existing) {
                    if (($existing['kind'] ?? '') === 'member_preference'
                        && (int) ($existing['data']['crmPersonId'] ?? 0) === $newPersonId
                        && ($existing['data']['status'] ?? '') === 'active'
                    ) {
                        throw new OperationsValidationException([
                            'preference' => 'Member app preferences already exist for this account.',
                        ]);
                    }
                }
            }
            if ($action === 'created' && ($record['kind'] ?? '') === 'member_service_request') {
                $newPersonId = (int) ($record['data']['crmPersonId'] ?? 0);
                $newType = (string) ($record['data']['requestType'] ?? '');
                foreach ($projection as $existing) {
                    if (($existing['kind'] ?? '') === 'member_service_request'
                        && (int) ($existing['data']['crmPersonId'] ?? 0) === $newPersonId
                        && ($existing['data']['requestType'] ?? '') === $newType
                        && in_array($existing['data']['status'] ?? '', ['submitted', 'in_review'], true)
                    ) {
                        throw new OperationsValidationException([
                            'requestType' => 'An active request of this type already exists for this account.',
                        ]);
                    }
                }
            }
            $event = [
                'schemaVersion' => OPERATIONS_SCHEMA_VERSION,
                'eventId' => uuidV4(),
                'action' => $action,
                'occurredAt' => (string) ($record['updatedAt'] ?? ''),
                'record' => $record,
            ];
            fseek($handle, 0, SEEK_END);
            $line = json_encode($event, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
            if (fwrite($handle, $line) !== strlen($line) || !fflush($handle)) {
                throw new RuntimeException('Unable to save the temple-operations record.');
            }
            flock($handle, LOCK_UN);
        } catch (JsonException $error) {
            throw new RuntimeException('Unable to encode the temple-operations record.', 0, $error);
        } finally {
            fclose($handle);
        }
        chmod($this->path, 0600);
        return $record;
    }

    /** @return array<int, array<string, mixed>> */
    public function all(?string $kind = null): array
    {
        if (!is_file($this->path)) {
            return [];
        }
        $handle = fopen($this->path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Unable to read the private temple-operations store.');
        }
        try {
            if (!flock($handle, LOCK_SH)) {
                throw new RuntimeException('Unable to lock the private temple-operations store for reading.');
            }
            $records = array_values($this->projectHandle($handle));
            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }
        if ($kind !== null) {
            $records = array_values(array_filter($records, static fn (array $record): bool => ($record['kind'] ?? '') === $kind));
        }
        usort($records, static fn (array $left, array $right): int => strcmp((string) ($right['updatedAt'] ?? ''), (string) ($left['updatedAt'] ?? '')));
        return $records;
    }

    /** @return array<string, mixed>|null */
    public function find(string $id): ?array
    {
        foreach ($this->all() as $record) {
            if (hash_equals((string) ($record['id'] ?? ''), $id)) {
                return $record;
            }
        }
        return null;
    }

    private function prepareDirectory(): void
    {
        $directory = dirname($this->path);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create the private temple-operations directory.');
        }
        chmod($directory, 0700);
    }

    /** @param resource $handle
     *  @return array<string, array<string, mixed>>
     */
    private function projectHandle($handle): array
    {
        rewind($handle);
        $records = [];
        while (($line = fgets($handle)) !== false) {
            if (trim($line) === '') {
                continue;
            }
            try {
                $event = json_decode($line, true, 64, JSON_THROW_ON_ERROR);
            } catch (JsonException $error) {
                throw new RuntimeException('The temple-operations audit log contains invalid JSON.', 0, $error);
            }
            if (!is_array($event) || !is_array($event['record'] ?? null)) {
                throw new RuntimeException('The temple-operations audit log contains an invalid event.');
            }
            $id = (string) ($event['record']['id'] ?? '');
            if (preg_match('/^[a-f0-9-]{36}$/', $id) !== 1) {
                throw new RuntimeException('The temple-operations audit log contains an invalid record ID.');
            }
            $records[$id] = $event['record'];
        }
        return $records;
    }
}

final class JsonNonceStore
{
    public function __construct(private readonly string $path)
    {
    }

    public function consume(string $nonce, int $expiresAt, ?int $now = null): bool
    {
        $directory = dirname($this->path);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create the private sign-on directory.');
        }
        chmod($directory, 0700);
        $handle = fopen($this->path, 'c+b');
        if ($handle === false) {
            throw new RuntimeException('Unable to open the sign-on replay store.');
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException('Unable to lock the sign-on replay store.');
            }
            $contents = stream_get_contents($handle);
            $state = $contents === '' ? [] : json_decode($contents, true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($state)) {
                $state = [];
            }
            $timestamp = $now ?? time();
            foreach ($state as $key => $expiry) {
                if (!is_int($expiry) || $expiry < $timestamp) {
                    unset($state[$key]);
                }
            }
            $key = hash('sha256', $nonce);
            $fresh = !array_key_exists($key, $state);
            if ($fresh) {
                $state[$key] = $expiresAt;
            }
            rewind($handle);
            ftruncate($handle, 0);
            $encoded = json_encode($state, JSON_THROW_ON_ERROR);
            if (fwrite($handle, $encoded) !== strlen($encoded) || !fflush($handle)) {
                throw new RuntimeException('Unable to update the sign-on replay store.');
            }
            flock($handle, LOCK_UN);
        } catch (JsonException $error) {
            throw new RuntimeException('The sign-on replay store contains invalid JSON.', 0, $error);
        } finally {
            fclose($handle);
        }
        chmod($this->path, 0600);
        return $fresh;
    }
}

final class FileRateLimiter
{
    public function __construct(private readonly string $path, private readonly string $hashKey)
    {
    }

    public function allow(string $identity, int $maximum, int $windowSeconds, ?int $now = null): bool
    {
        $directory = dirname($this->path);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create the private rate-limit directory.');
        }
        $handle = fopen($this->path, 'c+b');
        if ($handle === false) {
            throw new RuntimeException('Unable to open the private rate-limit store.');
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException('Unable to lock the private rate-limit store.');
            }
            $contents = stream_get_contents($handle);
            $state = $contents === '' ? [] : json_decode($contents, true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($state)) {
                $state = [];
            }
            $timestamp = $now ?? time();
            $cutoff = $timestamp - $windowSeconds;
            $key = hash_hmac('sha256', $identity, $this->hashKey);
            $attempts = array_values(array_filter(
                is_array($state[$key] ?? null) ? $state[$key] : [],
                static fn (mixed $attempt): bool => is_int($attempt) && $attempt > $cutoff
            ));
            $allowed = count($attempts) < $maximum;
            if ($allowed) {
                $attempts[] = $timestamp;
            }
            $state = [$key => $attempts] + array_filter($state, static fn (mixed $entries): bool => is_array($entries));
            if (count($state) > 5000) {
                $state = array_slice($state, 0, 5000, true);
            }
            rewind($handle);
            ftruncate($handle, 0);
            $encoded = json_encode($state, JSON_THROW_ON_ERROR);
            if (fwrite($handle, $encoded) !== strlen($encoded) || !fflush($handle)) {
                throw new RuntimeException('Unable to update the private rate-limit store.');
            }
            flock($handle, LOCK_UN);
        } catch (JsonException $error) {
            throw new RuntimeException('The private rate-limit store contains invalid JSON.', 0, $error);
        } finally {
            fclose($handle);
        }
        chmod($this->path, 0600);
        return $allowed;
    }
}

function base64UrlEncode(string $value): string
{
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

function base64UrlDecode(string $value): string
{
    if ($value === '' || preg_match('/^[A-Za-z0-9_-]+$/', $value) !== 1) {
        throw new OperationsAuthenticationException('The access assertion is malformed.');
    }
    $padding = (4 - strlen($value) % 4) % 4;
    $decoded = base64_decode(strtr($value . str_repeat('=', $padding), '-_', '+/'), true);
    if ($decoded === false || !hash_equals($value, base64UrlEncode($decoded))) {
        throw new OperationsAuthenticationException('The access assertion is malformed.');
    }
    return $decoded;
}

/** @return array<string, mixed> */
function verifyAccessAssertion(string $assertion, string $key, ?int $now = null): array
{
    if (strlen($key) < 32) {
        throw new OperationsAuthenticationException('Temple Operations access is not configured.');
    }
    $parts = explode('.', $assertion);
    if (count($parts) !== 2) {
        throw new OperationsAuthenticationException('The access assertion is malformed.');
    }
    [$payload, $signature] = $parts;
    if (!hash_equals(base64UrlEncode(hash_hmac('sha256', $payload, $key, true)), $signature)) {
        throw new OperationsAuthenticationException('The access assertion signature is invalid.');
    }
    try {
        $claims = json_decode(base64UrlDecode($payload), true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException $error) {
        throw new OperationsAuthenticationException('The access assertion payload is invalid.', 0, $error);
    }
    if (!is_array($claims)) {
        throw new OperationsAuthenticationException('The access assertion payload is invalid.');
    }
    $timestamp = $now ?? time();
    $issuedAt = filter_var($claims['iat'] ?? null, FILTER_VALIDATE_INT);
    $expiresAt = filter_var($claims['exp'] ?? null, FILTER_VALIDATE_INT);
    $subject = (string) ($claims['sub'] ?? '');
    $nonce = (string) ($claims['jti'] ?? '');
    $roles = array_values(array_unique(array_filter(
        is_array($claims['roles'] ?? null) ? $claims['roles'] : [],
        static fn (mixed $role): bool => is_string($role) && ($role === 'member' || in_array($role, STAFF_ROLES, true))
    )));
    if (
        filter_var($claims['v'] ?? null, FILTER_VALIDATE_INT) !== OPERATIONS_SCHEMA_VERSION
        || ($claims['iss'] ?? '') !== ACCESS_ISSUER
        || ($claims['aud'] ?? '') !== ACCESS_AUDIENCE
        || preg_match('/^[1-9][0-9]*$/', $subject) !== 1
        || !is_int($issuedAt)
        || !is_int($expiresAt)
        || $issuedAt > $timestamp + 30
        || $expiresAt < $timestamp
        || $expiresAt <= $issuedAt
        || $expiresAt - $issuedAt > 120
        || preg_match('/^[a-f0-9]{32}$/', $nonce) !== 1
        || !in_array('member', $roles, true)
    ) {
        throw new OperationsAuthenticationException('The access assertion claims are invalid or expired.');
    }
    $claims['sub'] = $subject;
    $claims['roles'] = $roles;
    $claims['name'] = cleanText($claims['name'] ?? '', 120);
    $email = normalizeEmail($claims['email'] ?? '');
    $claims['email'] = $email ?? '';
    $claims['iat'] = $issuedAt;
    $claims['exp'] = $expiresAt;
    $claims['jti'] = $nonce;
    return $claims;
}

/** @param string[] $roles */
function canManageKind(array $roles, string $kind): bool
{
    if (in_array('admin', $roles, true)) {
        return true;
    }
    $definition = recordDefinitions()[$kind] ?? null;
    return is_array($definition) && in_array((string) $definition['role'], $roles, true);
}

/** @param array<int, array<string, mixed>> $records
 *  @return array<string, int|float>
 */
function reportSummary(array $records): array
{
    $summary = [
        'publishedOfferings' => 0,
        'pendingRegistrations' => 0,
        'openSevaShifts' => 0,
        'unassignedInquiries' => 0,
        'activeCampaigns' => 0,
        'receivedContributions' => 0.0,
    ];
    foreach ($records as $record) {
        $kind = (string) ($record['kind'] ?? '');
        $data = is_array($record['data'] ?? null) ? $record['data'] : [];
        $status = (string) ($data['status'] ?? '');
        if (in_array($kind, ['event', 'program'], true) && $status === 'published') {
            $summary['publishedOfferings']++;
        } elseif ($kind === 'registration' && in_array($status, ['submitted', 'waitlisted'], true)) {
            $summary['pendingRegistrations']++;
        } elseif ($kind === 'volunteer_shift' && $status === 'open') {
            $summary['openSevaShifts']++;
        } elseif ($kind === 'inquiry' && $status !== 'closed' && ($data['assignee'] ?? '') === '') {
            $summary['unassignedInquiries']++;
        } elseif ($kind === 'fundraising_campaign' && $status === 'published') {
            $summary['activeCampaigns']++;
        } elseif ($kind === 'pledge' && in_array($status, ['received', 'receipted'], true)) {
            $summary['receivedContributions'] += (float) ($data['amount'] ?? 0);
        }
    }
    $summary['receivedContributions'] = round((float) $summary['receivedContributions'], 2);
    return $summary;
}

/** @return array<int, array{kind: string, data: array<string, mixed>}> */
function websiteStarterTemplates(): array
{
    return [
        ['kind' => 'event', 'data' => [
            'title' => 'Sunday Love Feast',
            'summary' => 'Weekly darshan, kirtan, class, arati, and prasadam. Confirm the current schedule before publishing.',
            'startAt' => '2026-08-23T10:30', 'endAt' => '2026-08-23T14:00',
            'location' => 'ISKCON of Round Rock', 'recurrence' => 'Every Sunday', 'capacity' => 0,
            'parkingNotes' => '', 'prasadamPlan' => 'Enter the expected prasadam count.', 'status' => 'draft',
        ]],
        ['kind' => 'program', 'data' => [
            'title' => 'Gopal Vidya',
            'summary' => 'Foundational Krishna-conscious learning. Confirm placement guidance, teachers, and term dates before publishing.',
            'learningTrack' => 'gopal-vidya', 'ageRange' => 'Confirm Gopal Vidya placement guidance', 'term' => 'Upcoming term',
            'schedule' => 'Confirm current Sunday schedule', 'location' => 'ISKCON of Round Rock',
            'instructor' => 'Confirm teacher', 'resourceUrl' => '', 'capacity' => 0, 'waitlistEnabled' => true, 'status' => 'draft',
        ]],
        ['kind' => 'program', 'data' => [
            'title' => 'Govinda Vidya',
            'summary' => 'Intermediate Krishna-conscious study and practice. Confirm placement guidance, teachers, and term dates before publishing.',
            'learningTrack' => 'govinda-vidya', 'ageRange' => 'Confirm Govinda Vidya placement guidance', 'term' => 'Upcoming term',
            'schedule' => 'Confirm current Sunday schedule', 'location' => 'ISKCON of Round Rock',
            'instructor' => 'Confirm teacher', 'resourceUrl' => '', 'capacity' => 0, 'waitlistEnabled' => true, 'status' => 'draft',
        ]],
        ['kind' => 'program', 'data' => [
            'title' => 'Gauranga Vidya',
            'summary' => 'Advanced Krishna-conscious study, discussion, and service. Confirm placement guidance, teachers, and term dates before publishing.',
            'learningTrack' => 'gauranga-vidya', 'ageRange' => 'Confirm Gauranga Vidya placement guidance', 'term' => 'Upcoming term',
            'schedule' => 'Confirm current Sunday schedule', 'location' => 'ISKCON of Round Rock',
            'instructor' => 'Confirm teacher', 'resourceUrl' => '', 'capacity' => 0, 'waitlistEnabled' => true, 'status' => 'draft',
        ]],
        ['kind' => 'program', 'data' => [
            'title' => 'Discover Yourself — Bhagavad-gita Course',
            'summary' => 'Introductory Bhagavad-gita course. Confirm the next cohort dates and facilitator before publishing.',
            'learningTrack' => 'general', 'ageRange' => 'Adults and older youth', 'term' => 'Next cohort', 'schedule' => 'Confirm course schedule',
            'location' => 'ISKCON of Round Rock', 'instructor' => 'Confirm facilitator', 'resourceUrl' => '', 'capacity' => 0, 'waitlistEnabled' => true, 'status' => 'draft',
        ]],
        ['kind' => 'program', 'data' => [
            'title' => 'Bharatanatyam Classes',
            'summary' => 'Class registration and attendance tracking. Confirm instructor, age guidance, fees, and term dates before publishing.',
            'learningTrack' => 'general', 'ageRange' => 'Confirm placement guidance', 'term' => 'Upcoming term', 'schedule' => 'Confirm class schedule',
            'location' => 'ISKCON of Round Rock', 'instructor' => 'Confirm instructor', 'resourceUrl' => '', 'capacity' => 0, 'waitlistEnabled' => true, 'status' => 'draft',
        ]],
        ['kind' => 'fundraising_campaign', 'data' => [
            'title' => 'Temple Renovation Seva',
            'summary' => 'Track renovation pledges and received contributions across approved payment methods.',
            'goal' => 0, 'currency' => 'USD', 'allowedMethods' => 'PayPal, Zelle, Venmo, check, and corporate match',
            'donorWallThreshold' => 5000, 'status' => 'draft',
        ]],
        ['kind' => 'site_content', 'data' => [
            'title' => 'Janmashtami festival information',
            'summary' => 'Prepare one approved source for the festival schedule, children’s activities, parking, shuttle, seva, and prasadam information.',
            'contentType' => 'festival', 'linkUrl' => '', 'publishStart' => '', 'publishEnd' => '', 'status' => 'draft',
        ]],
    ];
}
