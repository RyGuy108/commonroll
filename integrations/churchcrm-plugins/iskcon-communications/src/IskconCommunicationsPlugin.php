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
        return dgettext('iskcon-communications', 'ISKCON Communication Audiences');
    }

    public function getDescription(): string
    {
        return dgettext(
            'iskcon-communications',
            'Builds consent-aware email and WhatsApp audiences for nominated coordinators.'
        );
    }

    public function boot(): void
    {
    }

    public function isConfigured(): bool
    {
        return $this->nominatedUserIds() !== [];
    }

    public function canCurrentUserManage(): bool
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

    public function getMenuItems(): array
    {
        if (!$this->isEnabled() || !$this->canCurrentUserManage()) {
            return [];
        }

        return [[
            'parent' => 'people',
            'label' => dgettext('iskcon-communications', 'Communication audiences'),
            'url' => 'plugins/iskcon-communications/audiences',
            'icon' => 'fa-users-viewfinder',
        ]];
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

        return (new AudienceBuilder())->build($this->loadPeople(), $channel, $interest);
    }

    public function recordExport(string $channel, string $interest, int $recipientCount): void
    {
        if (!$this->canCurrentUserManage()) {
            throw new RuntimeException('The current user is not nominated to export communication audiences.');
        }

        LoggerUtils::getAppLogger()->notice('Communication audience exported', [
            'plugin' => $this->getId(),
            'coordinatorUserId' => (int) AuthenticationManager::getCurrentUser()->getId(),
            'channel' => $channel,
            'interest' => $interest,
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
    private function nominatedUserIds(): array
    {
        $ids = [];
        foreach (explode(',', (string) getenv('ISKCON_COMMUNICATION_ALLOWED_USER_IDS')) as $candidate) {
            $candidate = trim($candidate);
            if (preg_match('/^[1-9][0-9]*$/', $candidate) === 1) {
                $ids[(int) $candidate] = true;
            }
        }

        return array_keys($ids);
    }
}
