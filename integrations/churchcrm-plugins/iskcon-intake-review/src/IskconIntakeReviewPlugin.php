<?php

declare(strict_types=1);

namespace ChurchCRM\Plugins\IskconIntakeReview;

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\model\ChurchCRM\ListOptionQuery;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Plugin\AbstractPlugin;
use ChurchCRM\Service\PersonCustomFieldService;
use DateTimeImmutable;
use JsonException;
use Propel\Runtime\Propel;
use RuntimeException;

final class IskconIntakeReviewPlugin extends AbstractPlugin
{
    private static ?self $instance = null;

    public function __construct(string $basePath = '')
    {
        parent::__construct($basePath);
        self::$instance = $this;
    }

    public static function getInstance(): ?self
    {
        return self::$instance;
    }

    public function getId(): string
    {
        return 'iskcon-intake-review';
    }

    public function getName(): string
    {
        return dgettext('iskcon-intake-review', 'ISKCON Contact Intake Review');
    }

    public function getDescription(): string
    {
        return dgettext(
            'iskcon-intake-review',
            'Allows nominated ChurchCRM users to review and safely import approved contact intake records.'
        );
    }

    public function boot(): void
    {
    }

    public function isConfigured(): bool
    {
        return strlen($this->reviewKey()) >= 32
            && $this->reviewEndpoint() !== null
            && $this->nominatedUserIds() !== [];
    }

    public function getConfigurationError(): ?string
    {
        if (strlen($this->reviewKey()) < 32) {
            return dgettext('iskcon-intake-review', 'The review sign-on key is not configured.');
        }
        if ($this->reviewEndpoint() === null) {
            return dgettext('iskcon-intake-review', 'The review service address is not configured safely.');
        }
        if ($this->nominatedUserIds() === []) {
            return dgettext('iskcon-intake-review', 'No contact-intake reviewers have been nominated.');
        }

        return null;
    }

    public function canCurrentUserReview(): bool
    {
        if (!$this->isConfigured()) {
            return false;
        }

        try {
            $userId = (int) AuthenticationManager::getCurrentUser()->getId();
        } catch (\Throwable) {
            return false;
        }

        return in_array($userId, $this->nominatedUserIds(), true);
    }

    public function canCurrentUserImport(): bool
    {
        if (!$this->canCurrentUserReview()) {
            return false;
        }
        try {
            return AuthenticationManager::getCurrentUser()->isAddRecordsEnabled();
        } catch (\Throwable) {
            return false;
        }
    }

    public function getMenuItems(): array
    {
        if (!$this->isEnabled() || !$this->canCurrentUserReview()) {
            return [];
        }

        return [[
            'parent' => 'people',
            'label' => dgettext('iskcon-intake-review', 'Contact intake'),
            'url' => 'plugins/iskcon-intake-review/launch',
            'icon' => 'fa-clipboard-check',
        ]];
    }

    public function getReviewEndpoint(): string
    {
        $endpoint = $this->reviewEndpoint();
        if ($endpoint === null) {
            throw new RuntimeException('The review endpoint is unavailable.');
        }

        return $endpoint;
    }

    public function createReviewAssertion(?int $now = null): string
    {
        if (!$this->canCurrentUserReview()) {
            throw new RuntimeException('The current user is not nominated for contact-intake review.');
        }

        $issuedAt = $now ?? time();
        $claims = [
            'v' => 1,
            'iss' => 'iskcon-round-rock-crm',
            'aud' => 'iskcon-public-intake-review',
            'sub' => (string) AuthenticationManager::getCurrentUser()->getId(),
            'iat' => $issuedAt,
            'exp' => $issuedAt + 60,
            'jti' => bin2hex(random_bytes(16)),
        ];
        $payload = self::base64UrlEncode(json_encode($claims, JSON_THROW_ON_ERROR));
        $signature = self::base64UrlEncode(hash_hmac('sha256', $payload, $this->reviewKey(), true));

        return $payload . '.' . $signature;
    }

    /**
     * @return array<string, mixed>
     */
    public function verifyContactImportAssertion(string $assertion, ?int $now = null): array
    {
        if (!$this->canCurrentUserImport()) {
            throw new RuntimeException('The current user cannot import contact intake records.');
        }
        $claims = $this->verifySignedPayload($assertion);
        $timestamp = $now ?? time();
        $issuedAt = filter_var($claims['iat'] ?? null, FILTER_VALIDATE_INT);
        $expiresAt = filter_var($claims['exp'] ?? null, FILTER_VALIDATE_INT);
        $reviewerId = (string) ($claims['sub'] ?? '');
        $currentUserId = (string) AuthenticationManager::getCurrentUser()->getId();
        $nonce = (string) ($claims['jti'] ?? '');
        $submissionId = strtolower((string) ($claims['submissionId'] ?? ''));
        $decisionId = strtolower((string) ($claims['approvedDecisionId'] ?? ''));
        if (
            filter_var($claims['v'] ?? null, FILTER_VALIDATE_INT) !== 1
            || ($claims['iss'] ?? '') !== 'iskcon-public-intake-review'
            || ($claims['aud'] ?? '') !== 'iskcon-churchcrm-contact-import'
            || $reviewerId !== $currentUserId
            || !is_int($issuedAt)
            || !is_int($expiresAt)
            || $issuedAt > $timestamp + 30
            || $expiresAt < $timestamp
            || $expiresAt <= $issuedAt
            || $expiresAt - $issuedAt > 180
            || preg_match('/^[a-f0-9]{32}$/', $nonce) !== 1
            || preg_match('/^[a-f0-9-]{36}$/', $submissionId) !== 1
            || preg_match('/^[a-f0-9-]{36}$/', $decisionId) !== 1
        ) {
            throw new RuntimeException('The approved-contact handoff is invalid or expired.');
        }

        $contact = is_array($claims['contact'] ?? null) ? $claims['contact'] : [];
        $consent = is_array($claims['consent'] ?? null) ? $claims['consent'] : [];
        $firstName = $this->cleanText($contact['firstName'] ?? '', 50);
        $lastName = $this->cleanText($contact['lastName'] ?? '', 50);
        $email = $this->normalizeEmail($contact['email'] ?? '');
        $mobilePhone = $this->normalizePhone($contact['mobilePhone'] ?? '');
        $emailConsent = (string) ($consent['email'] ?? '');
        $whatsAppConsent = (string) ($consent['whatsApp'] ?? '');
        $origin = is_array($claims['origin'] ?? null) ? $claims['origin'] : [];
        $originType = (string) ($origin['type'] ?? '');
        $allowedConsent = $originType === 'website'
            ? ['confirmed', 'declined']
            : ['confirmed', 'declined', 'unknown'];
        if (
            $firstName === ''
            || $lastName === ''
            || $email === null
            || $mobilePhone === null
            || ($email === '' && $mobilePhone === '')
            || !in_array($originType, ['website', 'contact_migration'], true)
            || !in_array($emailConsent, $allowedConsent, true)
            || !in_array($whatsAppConsent, $allowedConsent, true)
        ) {
            throw new RuntimeException('The approved contact contains invalid fields.');
        }

        $contactSources = [];
        foreach (is_array($origin['contactSources'] ?? null) ? $origin['contactSources'] : [] as $source) {
            $source = $this->cleanText($source, 30);
            if (!in_array($source, ['Google Sheets', 'Email List', 'WhatsApp', 'Website'], true)) {
                throw new RuntimeException('The approved contact contains invalid provenance.');
            }
            $contactSources[$source] = true;
        }
        $migrationBatchId = strtolower($this->cleanText($origin['migrationBatchId'] ?? '', 36));
        $sourceRows = [];
        foreach (is_array($origin['sourceRows'] ?? null) ? $origin['sourceRows'] : [] as $sourceRow) {
            $sourceRow = $this->cleanText($sourceRow, 60);
            if (preg_match('/^(Google Sheets|Email List|WhatsApp|Website):(?:[2-9]|[1-9][0-9]+)$/', $sourceRow) !== 1) {
                throw new RuntimeException('The approved contact contains invalid provenance.');
            }
            [$sourceLabel] = explode(':', $sourceRow, 2);
            if (!isset($contactSources[$sourceLabel])) {
                throw new RuntimeException('The approved contact contains invalid provenance.');
            }
            $sourceRows[$sourceRow] = true;
        }
        if (
            ($originType === 'website' && (array_keys($contactSources) !== ['Website'] || $migrationBatchId !== '' || $sourceRows !== []))
            || ($originType === 'contact_migration' && (
                $contactSources === []
                || $sourceRows === []
                || preg_match('/^[a-f0-9-]{36}$/', $migrationBatchId) !== 1
            ))
        ) {
            throw new RuntimeException('The approved contact contains invalid provenance.');
        }

        $interests = [];
        foreach (is_array($claims['interests'] ?? null) ? $claims['interests'] : [] as $interest) {
            $cleanInterest = $this->cleanText($interest, 40);
            if ($cleanInterest !== '') {
                $interests[$cleanInterest] = true;
            }
        }

        $claims['submissionId'] = $submissionId;
        $claims['approvedDecisionId'] = $decisionId;
        $claims['contact'] = [
            'firstName' => $firstName,
            'lastName' => $lastName,
            'email' => $email,
            'mobilePhone' => $mobilePhone,
        ];
        $claims['consent'] = [
            'email' => $emailConsent,
            'whatsApp' => $whatsAppConsent,
        ];
        $claims['interests'] = array_keys($interests);
        $claims['submittedAt'] = $this->cleanText($claims['submittedAt'] ?? '', 40);
        $claims['origin'] = [
            'type' => $originType,
            'contactSources' => array_keys($contactSources),
            'migrationBatchId' => $migrationBatchId,
            'sourceRows' => array_keys($sourceRows),
        ];
        return $claims;
    }

    /**
     * @param array<string, mixed> $claims
     * @return array{action: string, matches: array<int, array{id: int, name: string, matchedBy: string, sameName: bool}>}
     */
    public function planContactImport(array $claims): array
    {
        if (
            !$this->canCurrentUserImport()
            || (string) ($claims['sub'] ?? '') !== (string) AuthenticationManager::getCurrentUser()->getId()
        ) {
            throw new RuntimeException('The approved-contact handoff belongs to a different ChurchCRM user.');
        }
        $contact = $claims['contact'];
        $incomingEmail = (string) $contact['email'];
        $incomingPhone = (string) $contact['mobilePhone'];
        $incomingName = $this->normalizeName((string) $contact['firstName'], (string) $contact['lastName']);
        $matches = [];
        foreach (PersonQuery::create()->find() as $person) {
            $matchedBy = [];
            $personEmail = $this->normalizeEmail((string) $person->getEmail());
            $personPhone = $this->normalizePhone((string) $person->getCellPhone());
            if ($incomingEmail !== '' && $personEmail === $incomingEmail) {
                $matchedBy[] = 'email';
            }
            if ($incomingPhone !== '' && $personPhone === $incomingPhone) {
                $matchedBy[] = 'mobile phone';
            }
            if ($matchedBy === []) {
                continue;
            }
            $personId = (int) $person->getId();
            $matches[$personId] = [
                'id' => $personId,
                'name' => trim((string) $person->getFirstName() . ' ' . (string) $person->getLastName()),
                'matchedBy' => implode(' and ', $matchedBy),
                'sameName' => $incomingName === $this->normalizeName(
                    (string) $person->getFirstName(),
                    (string) $person->getLastName()
                ),
            ];
        }

        return [
            'action' => match (count($matches)) {
                0 => 'create',
                1 => 'link_existing',
                default => 'conflict',
            },
            'matches' => array_values($matches),
        ];
    }

    /** @param array<string, mixed> $claims */
    public function createApprovedContact(array $claims): int
    {
        $plan = $this->planContactImport($claims);
        if ($plan['action'] !== 'create') {
            throw new RuntimeException('The contact now matches an existing ChurchCRM person. Review it again.');
        }

        $connection = Propel::getConnection();
        $connection->beginTransaction();
        try {
            $contact = $claims['contact'];
            $person = new Person();
            $person
                ->setFirstName((string) $contact['firstName'])
                ->setLastName((string) $contact['lastName'])
                ->setEmail((string) $contact['email'])
                ->setCellPhone((string) $contact['mobilePhone'])
                ->setDateEntered(new DateTimeImmutable())
                ->setEnteredBy(AuthenticationManager::getCurrentUser()->getId());

            $guest = ListOptionQuery::create()
                ->filterById(1)
                ->filterByOptionName('Guest')
                ->findOne($connection);
            if ($guest !== null) {
                $person->setClsId((int) $guest->getOptionId());
            }
            $person->save($connection);

            $origin = $claims['origin'];
            $customFields = [
                'Contact Source' => implode('; ', $origin['contactSources']),
                'Email Consent' => ucfirst((string) $claims['consent']['email']),
                'WhatsApp Consent' => ucfirst((string) $claims['consent']['whatsApp']),
            ];
            if ($origin['type'] === 'website') {
                $customFields += [
                    'Website Submission ID' => (string) $claims['submissionId'],
                    'Website Submitted At' => (string) $claims['submittedAt'],
                    'Website Interests' => implode(', ', $claims['interests']),
                ];
            } else {
                $customFields += [
                    'Migration Batch ID' => (string) $origin['migrationBatchId'],
                    'Migration Source Rows' => mb_substr(implode('; ', $origin['sourceRows']), 0, 100),
                ];
            }
            (new PersonCustomFieldService())->upsertByName((int) $person->getId(), $customFields, $connection);
            $connection->commit();
            return (int) $person->getId();
        } catch (\Throwable $error) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $error;
        }
    }

    public function createImportReceiptAssertion(
        string $submissionId,
        int $personId,
        string $outcome,
        ?int $now = null
    ): string {
        if (
            preg_match('/^[a-f0-9-]{36}$/', $submissionId) !== 1
            || $personId < 1
            || !in_array($outcome, ['created', 'linked_existing'], true)
        ) {
            throw new RuntimeException('The contact import result is invalid.');
        }
        $issuedAt = $now ?? time();
        return $this->signPayload([
            'v' => 1,
            'iss' => 'iskcon-round-rock-crm',
            'aud' => 'iskcon-public-intake-import-receipt',
            'sub' => (string) AuthenticationManager::getCurrentUser()->getId(),
            'iat' => $issuedAt,
            'exp' => $issuedAt + 60,
            'jti' => bin2hex(random_bytes(16)),
            'submissionId' => strtolower($submissionId),
            'personId' => $personId,
            'outcome' => $outcome,
        ]);
    }

    public function getImportReceiptEndpoint(): string
    {
        $reviewEndpoint = $this->getReviewEndpoint();
        $origin = (string) parse_url($reviewEndpoint, PHP_URL_SCHEME) . '://'
            . (string) parse_url($reviewEndpoint, PHP_URL_HOST);
        $port = parse_url($reviewEndpoint, PHP_URL_PORT);
        if (is_int($port)) {
            $origin .= ':' . $port;
        }
        return $origin . '/admin/review/import-result';
    }

    public function getReviewDashboardUrl(): string
    {
        return dirname($this->getImportReceiptEndpoint()) . '?status=approved';
    }

    /** @return int[] */
    private function nominatedUserIds(): array
    {
        $ids = [];
        foreach (explode(',', (string) getenv('ISKCON_REVIEW_ALLOWED_USER_IDS')) as $candidate) {
            $candidate = trim($candidate);
            if (preg_match('/^[1-9][0-9]*$/', $candidate) === 1) {
                $ids[(int) $candidate] = true;
            }
        }

        return array_keys($ids);
    }

    private function reviewKey(): string
    {
        return $this->secretValue('ISKCON_REVIEW_SSO_KEY');
    }

    private function secretValue(string $name): string
    {
        $directValue = trim((string) getenv($name));
        $file = trim((string) getenv($name . '_FILE'));
        if ($directValue !== '' && $file !== '') {
            return '';
        }
        if ($file === '') {
            return $directValue;
        }
        if (!is_file($file) || !is_readable($file)) {
            return '';
        }
        $size = filesize($file);
        if (!is_int($size) || $size < 1 || $size > 8192) {
            return '';
        }
        $value = file_get_contents($file);
        if (!is_string($value) || str_contains($value, "\0")) {
            return '';
        }

        return trim($value);
    }

    private function reviewEndpoint(): ?string
    {
        $endpoint = trim((string) getenv('ISKCON_REVIEW_URL'));
        if ($endpoint === '' || filter_var($endpoint, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $scheme = strtolower((string) parse_url($endpoint, PHP_URL_SCHEME));
        $environment = (string) getenv('ISKCON_INTAKE_ENV');
        if ($scheme !== 'https' && !($environment !== 'production' && $scheme === 'http')) {
            return null;
        }

        return $endpoint;
    }

    /** @return array<string, mixed> */
    private function verifySignedPayload(string $assertion): array
    {
        $parts = explode('.', $assertion);
        if (count($parts) !== 2) {
            throw new RuntimeException('The approved-contact handoff is malformed.');
        }
        [$payload, $signature] = $parts;
        $expected = self::base64UrlEncode(hash_hmac('sha256', $payload, $this->reviewKey(), true));
        if (!hash_equals($expected, $signature)) {
            throw new RuntimeException('The approved-contact handoff signature is invalid.');
        }
        try {
            $decoded = sodium_base642bin($payload, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        } catch (\SodiumException $error) {
            throw new RuntimeException('The approved-contact handoff payload is invalid.', 0, $error);
        }
        if (!hash_equals($payload, self::base64UrlEncode($decoded))) {
            throw new RuntimeException('The approved-contact handoff payload is invalid.');
        }
        try {
            $claims = json_decode($decoded, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new RuntimeException('The approved-contact handoff payload is invalid.', 0, $error);
        }
        if (!is_array($claims)) {
            throw new RuntimeException('The approved-contact handoff payload is invalid.');
        }
        return $claims;
    }

    /** @param array<string, mixed> $claims */
    private function signPayload(array $claims): string
    {
        $payload = self::base64UrlEncode(json_encode($claims, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        return $payload . '.' . self::base64UrlEncode(hash_hmac('sha256', $payload, $this->reviewKey(), true));
    }

    private function cleanText(mixed $value, int $maximumLength): string
    {
        $clean = is_scalar($value) ? strip_tags((string) $value) : '';
        $clean = trim((string) preg_replace('/\s+/u', ' ', $clean));
        if (mb_strlen($clean) > $maximumLength) {
            throw new RuntimeException('The approved contact contains an overlong field.');
        }
        return $clean;
    }

    private function normalizeEmail(mixed $value): ?string
    {
        $email = strtolower(trim(is_scalar($value) ? (string) $value : ''));
        if ($email === '') {
            return '';
        }
        if (mb_strlen($email) > 50 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }
        return $email;
    }

    private function normalizePhone(mixed $value): ?string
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

    private function normalizeName(string $firstName, string $lastName): string
    {
        return mb_strtolower(trim($firstName) . '|' . trim($lastName));
    }

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
