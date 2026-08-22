<?php

declare(strict_types=1);

namespace ChurchCRM\Plugins\IskconCommunications;

use Closure;
use InvalidArgumentException;

final class AudienceBuilder
{
    public const CHANNELS = ['email', 'whatsapp'];

    public const INTERESTS = [
        'all' => 'All confirmed contacts',
        'events' => 'Temple events and festivals',
        'newsletter' => 'Temple news',
        'classes' => 'Classes and spiritual education',
        'volunteering' => 'Seva and volunteer opportunities',
        'children-youth' => 'Children and youth programs',
        'bhakti-vriksha' => 'Bhakti Vriksha groups',
    ];

    public function __construct(private readonly ?Closure $isSuppressed = null)
    {
    }

    /**
     * @param array<int, array<string, mixed>> $people
     * @return array{
     *   channel: string,
     *   interest: string,
     *   recipients: array<int, array{personIds: int[], names: string[], contact: string, sources: string[], interests: string[]}>,
     *   summary: array<string, int>
     * }
     */
    public function build(array $people, string $channel, string $interest = 'all'): array
    {
        if (!in_array($channel, self::CHANNELS, true)) {
            throw new InvalidArgumentException('Select email or WhatsApp.');
        }
        if (!array_key_exists($interest, self::INTERESTS)) {
            throw new InvalidArgumentException('Select a supported communication interest.');
        }

        $summary = [
            'totalPeople' => count($people),
            'eligibleRecipients' => 0,
            'representedPeople' => 0,
            'inactiveFamilyPeople' => 0,
            'missingContactPeople' => 0,
            'consentBlockedRecipients' => 0,
            'doNotEmailRecipients' => 0,
            'suppressedRecipients' => 0,
            'interestFilteredRecipients' => 0,
            'duplicatesMerged' => 0,
        ];
        $groups = [];
        foreach ($people as $person) {
            if (($person['familyActive'] ?? true) !== true) {
                $summary['inactiveFamilyPeople']++;
                continue;
            }
            $contact = $channel === 'email'
                ? self::normalizeEmail($person['email'] ?? '')
                : self::normalizePhone($person['mobilePhone'] ?? '');
            if ($contact === null || $contact === '') {
                $summary['missingContactPeople']++;
                continue;
            }
            $person['normalizedInterests'] = $this->normalizeInterests($person['interests'] ?? []);
            $groups[$contact][] = $person;
        }

        $recipients = [];
        foreach ($groups as $contact => $group) {
            $consentField = $channel === 'email' ? 'emailConsent' : 'whatsAppConsent';
            $allConfirmed = true;
            foreach ($group as $person) {
                if (strtolower(trim((string) ($person[$consentField] ?? ''))) !== 'confirmed') {
                    $allConfirmed = false;
                    break;
                }
            }
            if (!$allConfirmed) {
                $summary['consentBlockedRecipients']++;
                continue;
            }

            if ($channel === 'email' && array_filter(
                $group,
                static fn (array $person): bool => ($person['doNotEmail'] ?? false) === true
            ) !== []) {
                $summary['doNotEmailRecipients']++;
                continue;
            }

            if ($this->isSuppressed !== null && ($this->isSuppressed)($channel, $contact) === true) {
                $summary['suppressedRecipients']++;
                continue;
            }

            $selected = $group;
            if ($interest !== 'all') {
                $selected = array_values(array_filter(
                    $group,
                    static fn (array $person): bool => in_array(
                        $interest,
                        $person['normalizedInterests'] ?? [],
                        true
                    )
                ));
                if ($selected === []) {
                    $summary['interestFilteredRecipients']++;
                    continue;
                }
            }

            $personIds = [];
            $names = [];
            $sources = [];
            $interests = [];
            foreach ($selected as $person) {
                $personId = filter_var($person['id'] ?? null, FILTER_VALIDATE_INT);
                if (is_int($personId) && $personId > 0) {
                    $personIds[$personId] = true;
                }
                $name = $this->cleanText(
                    trim((string) ($person['firstName'] ?? '') . ' ' . (string) ($person['lastName'] ?? '')),
                    120
                );
                if ($name !== '') {
                    $names[$name] = true;
                }
                $source = $this->cleanText($person['source'] ?? '', 100);
                if ($source !== '') {
                    $sources[$source] = true;
                }
                foreach ($person['normalizedInterests'] ?? [] as $personInterest) {
                    $interests[$personInterest] = true;
                }
            }
            $personIds = array_keys($personIds);
            sort($personIds, SORT_NUMERIC);
            $names = array_keys($names);
            natcasesort($names);
            $sources = array_keys($sources);
            natcasesort($sources);
            $interests = array_keys($interests);
            sort($interests);

            $recipients[] = [
                'personIds' => array_values($personIds),
                'names' => array_values($names),
                'contact' => $contact,
                'sources' => array_values($sources),
                'interests' => array_values($interests),
            ];
            $summary['representedPeople'] += count($personIds);
            $summary['duplicatesMerged'] += max(0, count($personIds) - 1);
        }

        usort(
            $recipients,
            static fn (array $left, array $right): int => strcasecmp($left['contact'], $right['contact'])
        );
        $summary['eligibleRecipients'] = count($recipients);

        return [
            'channel' => $channel,
            'interest' => $interest,
            'recipients' => $recipients,
            'summary' => $summary,
        ];
    }

    public static function normalizeContact(string $channel, mixed $value): ?string
    {
        if (!in_array($channel, self::CHANNELS, true)) {
            throw new InvalidArgumentException('Select email or WhatsApp.');
        }

        return $channel === 'email' ? self::normalizeEmail($value) : self::normalizePhone($value);
    }

    private static function normalizeEmail(mixed $value): ?string
    {
        $email = strtolower(trim(is_scalar($value) ? (string) $value : ''));
        if ($email === '') {
            return '';
        }
        return filter_var($email, FILTER_VALIDATE_EMAIL) === false ? null : $email;
    }

    private static function normalizePhone(mixed $value): ?string
    {
        $phone = trim(is_scalar($value) ? (string) $value : '');
        if ($phone === '') {
            return '';
        }
        $hasPlus = str_starts_with($phone, '+');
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

    /** @return string[] */
    private function normalizeInterests(mixed $value): array
    {
        if (is_array($value)) {
            $candidates = $value;
        } else {
            $candidates = preg_split('/[,;]+/', is_scalar($value) ? (string) $value : '') ?: [];
        }
        $interests = [];
        foreach ($candidates as $candidate) {
            $candidate = strtolower(trim((string) $candidate));
            if ($candidate !== 'all' && array_key_exists($candidate, self::INTERESTS)) {
                $interests[$candidate] = true;
            }
        }
        return array_keys($interests);
    }

    private function cleanText(mixed $value, int $maximumLength): string
    {
        $text = is_scalar($value) ? strip_tags((string) $value) : '';
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        return mb_substr($text, 0, $maximumLength);
    }
}
