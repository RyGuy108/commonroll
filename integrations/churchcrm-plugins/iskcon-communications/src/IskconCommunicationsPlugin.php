<?php

declare(strict_types=1);

namespace ChurchCRM\Plugins\IskconCommunications;

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\model\ChurchCRM\PersonCustomMasterQuery;
use ChurchCRM\model\ChurchCRM\PersonCustomQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Plugin\AbstractPlugin;
use ChurchCRM\Service\PersonService;
use ChurchCRM\Utils\LoggerUtils;
use RuntimeException;
use Throwable;

final class IskconCommunicationsPlugin extends AbstractPlugin
{
    private const CUSTOM_FIELDS = [
        'source' => 'Contact Source',
        'emailConsent' => 'Email Consent',
        'whatsAppConsent' => 'WhatsApp Consent',
        'interests' => 'Website Interests',
    ];

    private const CUSTOM_ALIASES = [
        'source' => 'iskcon_source',
        'emailConsent' => 'iskcon_email_consent',
        'whatsAppConsent' => 'iskcon_whatsapp_consent',
        'interests' => 'iskcon_interests',
    ];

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
        return 'iskcon-communications';
    }

    public function getName(): string
    {
        return dgettext('iskcon-communications', 'ISKCON Communication Campaigns');
    }

    public function getDescription(): string
    {
        return dgettext(
            'iskcon-communications',
            'Builds consent-aware campaigns with separate coordinator and approver nominations.'
        );
    }

    public function boot(): void
    {
    }

    public function isConfigured(): bool
    {
        return $this->coordinatorUserIds() !== []
            && $this->approverUserIds() !== []
            && strlen($this->campaignKey()) >= 32
            && $this->communicationStateDirectory() !== null
            && $this->campaignEndpoint() !== null
            && $this->safeEndpoint(trim((string) getenv('ISKCON_CAMPAIGN_DRAFT_URL'))) !== null;
    }

    public function canCurrentUserManage(): bool
    {
        return $this->canCurrentUserCoordinate();
    }

    public function canCurrentUserCoordinate(): bool
    {
        if (!$this->isConfigured()) {
            return false;
        }

        try {
            $userId = (int) AuthenticationManager::getCurrentUser()->getId();
        } catch (Throwable) {
            return false;
        }

        return in_array($userId, $this->coordinatorUserIds(), true);
    }

    public function canCurrentUserApprove(): bool
    {
        if (!$this->isConfigured()) {
            return false;
        }
        try {
            return in_array($this->currentUserId(), $this->approverUserIds(), true);
        } catch (Throwable) {
            return false;
        }
    }

    public function canCurrentUserAccessCampaigns(): bool
    {
        return $this->canCurrentUserCoordinate() || $this->canCurrentUserApprove();
    }

    public function getMenuItems(): array
    {
        if (!$this->isEnabled() || !$this->canCurrentUserAccessCampaigns()) {
            return [];
        }

        return [
            [
                'parent' => 'people',
                'label' => dgettext('iskcon-communications', 'Communication campaigns'),
                'url' => 'plugins/iskcon-communications/campaigns/launch',
                'icon' => 'fa-users-viewfinder',
            ],
            [
                'parent' => 'people',
                'label' => dgettext('iskcon-communications', 'Delivery safety center'),
                'url' => 'plugins/iskcon-communications/delivery',
                'icon' => 'fa-shield-halved',
            ],
        ];
    }

    public function getCampaignEndpoint(): string
    {
        $endpoint = $this->campaignEndpoint();
        if ($endpoint === null) {
            throw new RuntimeException('The campaign approval service is unavailable.');
        }
        return $endpoint;
    }

    public function getCampaignDraftEndpoint(): string
    {
        $configured = trim((string) getenv('ISKCON_CAMPAIGN_DRAFT_URL'));
        $endpoint = $this->safeEndpoint($configured);
        if ($endpoint === null) {
            throw new RuntimeException('The campaign draft service is unavailable.');
        }
        return $endpoint;
    }

    public function createCampaignAccessAssertion(?int $now = null): string
    {
        if (!$this->canCurrentUserAccessCampaigns()) {
            throw new RuntimeException('The current user is not nominated for communication campaigns.');
        }
        $issuedAt = $now ?? time();
        return CampaignApproval::sign([
            'v' => 1,
            'iss' => 'iskcon-round-rock-crm',
            'aud' => 'iskcon-communication-campaigns',
            'scope' => 'campaign-access',
            'sub' => (string) $this->currentUserId(),
            'roles' => $this->currentUserRoles(),
            'iat' => $issuedAt,
            'exp' => $issuedAt + 60,
            'jti' => bin2hex(random_bytes(16)),
        ], $this->campaignKey());
    }

    /** @param array<string, mixed> $audience */
    public function createCampaignDraftAssertion(
        array $audience,
        string $title,
        string $message,
        ?int $now = null
    ): string {
        if (!$this->canCurrentUserCoordinate()) {
            throw new RuntimeException('The current user is not nominated to create communication campaigns.');
        }
        $issuedAt = $now ?? time();
        return CampaignApproval::sign([
            'v' => 1,
            'iss' => 'iskcon-round-rock-crm',
            'aud' => 'iskcon-communication-campaigns',
            'scope' => 'campaign-draft',
            'sub' => (string) $this->currentUserId(),
            'roles' => $this->currentUserRoles(),
            'iat' => $issuedAt,
            'exp' => $issuedAt + 60,
            'jti' => bin2hex(random_bytes(16)),
            'campaignId' => self::uuidV4(),
            'channel' => (string) ($audience['channel'] ?? ''),
            'interest' => (string) ($audience['interest'] ?? ''),
            'title' => $title,
            'message' => $message,
            'recipientCount' => count(is_array($audience['recipients'] ?? null) ? $audience['recipients'] : []),
            'audienceFingerprint' => CampaignApproval::audienceFingerprint(
                is_array($audience['recipients'] ?? null) ? $audience['recipients'] : []
            ),
        ], $this->campaignKey());
    }

    /** @return array<string, mixed> */
    public function verifyApprovedExportAssertion(string $assertion, ?int $now = null): array
    {
        if (!$this->canCurrentUserCoordinate()) {
            throw new RuntimeException('The current user is not nominated to export approved campaigns.');
        }
        $claims = CampaignApproval::verify($assertion, $this->campaignKey());
        $issuedAt = filter_var($claims['iat'] ?? null, FILTER_VALIDATE_INT);
        $expiresAt = filter_var($claims['exp'] ?? null, FILTER_VALIDATE_INT);
        $creatorId = filter_var($claims['sub'] ?? null, FILTER_VALIDATE_INT);
        $approverId = filter_var($claims['approverId'] ?? null, FILTER_VALIDATE_INT);
        $recipientCount = filter_var($claims['recipientCount'] ?? null, FILTER_VALIDATE_INT);
        $timestamp = $now ?? time();
        if (
            filter_var($claims['v'] ?? null, FILTER_VALIDATE_INT) !== 1
            || ($claims['iss'] ?? '') !== 'iskcon-communication-campaigns'
            || ($claims['aud'] ?? '') !== 'iskcon-round-rock-crm-campaign-export'
            || ($claims['scope'] ?? '') !== 'approved-export'
            || !is_int($issuedAt)
            || !is_int($expiresAt)
            || !is_int($creatorId)
            || $creatorId !== $this->currentUserId()
            || !is_int($approverId)
            || $approverId < 1
            || $approverId === $creatorId
            || !is_int($recipientCount)
            || $recipientCount < 1
            || $issuedAt > $timestamp + 30
            || $expiresAt < $timestamp
            || $expiresAt <= $issuedAt
            || $expiresAt - $issuedAt > 180
            || preg_match('/^[a-f0-9]{32}$/', (string) ($claims['jti'] ?? '')) !== 1
            || preg_match('/^[a-f0-9-]{36}$/', (string) ($claims['campaignId'] ?? '')) !== 1
            || preg_match('/^[a-f0-9-]{36}$/', (string) ($claims['approvalEventId'] ?? '')) !== 1
            || preg_match('/^[a-f0-9]{64}$/', (string) ($claims['audienceFingerprint'] ?? '')) !== 1
        ) {
            throw new RuntimeException('The campaign approval is invalid or expired.');
        }

        return $claims;
    }

    /**
     * @return array{
     *   channel: string,
     *   interest: string,
     *   recipients: array<int, array{personIds: int[], names: string[], contact: string, sources: string[], interests: string[]}>,
     *   summary: array<string, int>
     * }
     */
    public function buildAudience(string $channel, string $interest): array
    {
        if (!$this->canCurrentUserManage()) {
            throw new RuntimeException('The current user is not nominated to manage communication audiences.');
        }

        $suppressions = $this->suppressionRegistry();
        return (new AudienceBuilder(
            static fn (string $candidateChannel, string $contact): bool => $suppressions->isSuppressed(
                $candidateChannel,
                $contact
            )
        ))->build($this->loadPeople(), $channel, $interest);
    }

    /** @return array{mode: string, suppressions: array<string, int|string>, sandbox: array<string, int|string>} */
    public function deliveryStatus(): array
    {
        if (!$this->canCurrentUserAccessCampaigns()) {
            throw new RuntimeException('The current user is not nominated for communication campaigns.');
        }

        return [
            'mode' => $this->deliveryMode(),
            'suppressions' => $this->suppressionRegistry()->summary(),
            'sandbox' => $this->deliveryLedger()->summary(),
        ];
    }

    /** @return array{created: bool, eventId: string, channel: string, recordedAt: string} */
    public function suppressContact(string $channel, string $contact, string $reason): array
    {
        if (!$this->canCurrentUserCoordinate()) {
            throw new RuntimeException('The current user is not nominated to manage communication suppressions.');
        }

        $result = $this->suppressionRegistry()->suppress(
            $channel,
            $contact,
            $reason,
            'nominated-coordinator:' . $this->currentUserId()
        );
        LoggerUtils::getAppLogger()->notice('Communication contact suppression recorded', [
            'plugin' => $this->getId(),
            'eventId' => $result['eventId'],
            'channel' => $channel,
            'coordinatorUserId' => $this->currentUserId(),
            'created' => $result['created'],
        ]);

        return $result;
    }

    /** @return array{duplicate: bool, channel: string, status: string, recordedAt: string} */
    public function runDeliverySelfCheck(string $channel): array
    {
        if (!$this->canCurrentUserCoordinate()) {
            throw new RuntimeException('The current user is not nominated to run communication checks.');
        }
        $key = 'daily-self-check:' . gmdate('Y-m-d') . ':' . $channel;
        $result = $this->deliveryLedger()->runSelfCheck($channel, $key);
        LoggerUtils::getAppLogger()->notice('Communication sandbox delivery self-check completed', [
            'plugin' => $this->getId(),
            'channel' => $channel,
            'coordinatorUserId' => $this->currentUserId(),
            'duplicate' => $result['duplicate'],
        ]);

        return $result;
    }

    /** @param array<string, mixed> $approval */
    public function recordApprovedExport(array $approval, int $recipientCount): void
    {
        if (!$this->canCurrentUserCoordinate()) {
            throw new RuntimeException('The current user is not nominated to export approved campaigns.');
        }

        LoggerUtils::getAppLogger()->notice('Approved communication campaign audience exported', [
            'plugin' => $this->getId(),
            'campaignId' => (string) ($approval['campaignId'] ?? ''),
            'approvalEventId' => (string) ($approval['approvalEventId'] ?? ''),
            'coordinatorUserId' => $this->currentUserId(),
            'approverUserId' => (int) ($approval['approverId'] ?? 0),
            'channel' => (string) ($approval['channel'] ?? ''),
            'interest' => (string) ($approval['interest'] ?? ''),
            'recipientCount' => $recipientCount,
        ]);
    }

    /** @return array<int, array<string, mixed>> */
    private function loadPeople(): array
    {
        $definitions = PersonCustomMasterQuery::create()
            ->filterByName(array_values(self::CUSTOM_FIELDS))
            ->find();
        $byName = [];
        foreach ($definitions as $definition) {
            $name = (string) $definition->getName();
            if (isset($byName[$name])) {
                throw new AudienceConfigurationException(
                    'A required ISKCON person custom field is duplicated: ' . $name
                );
            }
            if (!AuthenticationManager::getCurrentUser()->isEnabledSecurity($definition->getFieldSecurity())) {
                throw new AudienceConfigurationException(
                    'Your ChurchCRM role cannot read a required communication-consent field.'
                );
            }
            $field = (string) $definition->getId();
            if (preg_match('/^c[1-9][0-9]*$/', $field) !== 1) {
                throw new AudienceConfigurationException(
                    'A required ISKCON person custom field has an invalid database mapping.'
                );
            }
            $byName[$name] = $field;
        }

        $missing = array_values(array_diff(array_values(self::CUSTOM_FIELDS), array_keys($byName)));
        if ($missing !== []) {
            throw new AudienceConfigurationException(
                'Required person custom fields are missing: ' . implode(', ', $missing)
            );
        }

        $customQuery = PersonCustomQuery::create();
        foreach (self::CUSTOM_FIELDS as $logicalName => $displayName) {
            $customQuery->addAsColumn(self::CUSTOM_ALIASES[$logicalName], $byName[$displayName]);
        }
        $customByPersonId = [];
        foreach ($customQuery->find() as $custom) {
            $values = $custom->getVirtualColumns();
            $customByPersonId[(int) $custom->getPerId()] = [
                'source' => (string) ($values[self::CUSTOM_ALIASES['source']] ?? ''),
                'emailConsent' => (string) ($values[self::CUSTOM_ALIASES['emailConsent']] ?? ''),
                'whatsAppConsent' => (string) ($values[self::CUSTOM_ALIASES['whatsAppConsent']] ?? ''),
                'interests' => (string) ($values[self::CUSTOM_ALIASES['interests']] ?? ''),
            ];
        }

        $people = PersonQuery::create()
            ->leftJoinWithFamily()
            ->orderById()
            ->find();
        $personIds = [];
        foreach ($people as $person) {
            $personIds[] = (int) $person->getId();
        }
        $doNotEmailSet = (new PersonService())->buildDoNotEmailSet($personIds);

        $result = [];
        foreach ($people as $person) {
            $personId = (int) $person->getId();
            $custom = $customByPersonId[$personId] ?? [
                'source' => '',
                'emailConsent' => '',
                'whatsAppConsent' => '',
                'interests' => '',
            ];
            $family = $person->getFamily();
            $result[] = [
                'id' => $personId,
                'firstName' => (string) $person->getFirstName(),
                'lastName' => (string) $person->getLastName(),
                'email' => (string) $person->getEmail(),
                'mobilePhone' => (string) $person->getCellPhone(),
                'familyActive' => $family === null || $family->getDateDeactivated() === null,
                'doNotEmail' => isset($doNotEmailSet[$personId]),
                ...$custom,
            ];
        }

        return $result;
    }

    /** @return int[] */
    private function currentUserId(): int
    {
        return (int) AuthenticationManager::getCurrentUser()->getId();
    }

    /** @return string[] */
    private function currentUserRoles(): array
    {
        $roles = [];
        $userId = $this->currentUserId();
        if (in_array($userId, $this->coordinatorUserIds(), true)) {
            $roles[] = 'coordinator';
        }
        if (in_array($userId, $this->approverUserIds(), true)) {
            $roles[] = 'approver';
        }

        return $roles;
    }

    /** @return int[] */
    private function coordinatorUserIds(): array
    {
        return $this->nominatedUserIds('ISKCON_COMMUNICATION_ALLOWED_USER_IDS');
    }

    /** @return int[] */
    private function approverUserIds(): array
    {
        return $this->nominatedUserIds('ISKCON_COMMUNICATION_APPROVER_USER_IDS');
    }

    /** @return int[] */
    private function nominatedUserIds(string $environmentName): array
    {
        $ids = [];
        foreach (explode(',', (string) getenv($environmentName)) as $candidate) {
            $candidate = trim($candidate);
            if (preg_match('/^[1-9][0-9]*$/', $candidate) === 1) {
                $ids[(int) $candidate] = true;
            }
        }

        return array_keys($ids);
    }

    private function campaignKey(): string
    {
        return $this->secretValue('ISKCON_CAMPAIGN_SSO_KEY');
    }

    private function suppressionRegistry(): SuppressionRegistry
    {
        $directory = $this->communicationStateDirectory();
        if ($directory === null) {
            throw new RuntimeException('Communication state storage is unavailable.');
        }
        return new SuppressionRegistry($directory . '/suppressions.jsonl', $this->campaignKey());
    }

    private function deliveryLedger(): SandboxDeliveryLedger
    {
        $directory = $this->communicationStateDirectory();
        if ($directory === null) {
            throw new RuntimeException('Communication state storage is unavailable.');
        }
        return new SandboxDeliveryLedger(
            $directory . '/delivery-events.jsonl',
            $this->campaignKey(),
            $this->deliveryMode()
        );
    }

    private function communicationStateDirectory(): ?string
    {
        $directory = rtrim(trim((string) getenv('ISKCON_COMMUNICATION_STATE_PATH')), '/');
        if (
            $directory === ''
            || !str_starts_with($directory, '/')
            || str_contains($directory, "\0")
            || preg_match('#(^|/)\.\.(/|$)#', $directory) === 1
            || in_array($directory, ['/', '/etc', '/home', '/srv', '/tmp', '/var', '/var/tmp'], true)
        ) {
            return null;
        }

        return $directory;
    }

    private function deliveryMode(): string
    {
        $mode = strtolower(trim((string) (getenv('ISKCON_COMMUNICATION_DELIVERY_MODE') ?: 'disabled')));
        return in_array($mode, ['disabled', 'sandbox'], true) ? $mode : 'disabled';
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

    private function campaignEndpoint(): ?string
    {
        return $this->safeEndpoint(trim((string) getenv('ISKCON_CAMPAIGN_URL')));
    }

    private function safeEndpoint(string $endpoint): ?string
    {
        $scheme = strtolower((string) parse_url($endpoint, PHP_URL_SCHEME));
        $isProduction = (getenv('ISKCON_CAMPAIGN_ENV') ?: 'production') === 'production';
        if (
            filter_var($endpoint, FILTER_VALIDATE_URL) === false
            || !in_array($scheme, ['http', 'https'], true)
            || ($isProduction && $scheme !== 'https')
        ) {
            return null;
        }
        return $endpoint;
    }

    private static function uuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
            . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }
}
