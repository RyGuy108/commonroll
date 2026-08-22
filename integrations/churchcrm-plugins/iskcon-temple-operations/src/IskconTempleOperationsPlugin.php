<?php

declare(strict_types=1);

namespace ChurchCRM\Plugins\IskconTempleOperations;

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Plugin\AbstractPlugin;
use JsonException;
use RuntimeException;
use Throwable;

final class IskconTempleOperationsPlugin extends AbstractPlugin
{
    private const STAFF_ROLES = ['admin', 'programs', 'volunteers', 'care', 'finance', 'publisher'];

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
        return 'iskcon-temple-operations';
    }

    public function getName(): string
    {
        return dgettext('iskcon-temple-operations', 'ISKCON Temple Operations');
    }

    public function getDescription(): string
    {
        return dgettext(
            'iskcon-temple-operations',
            'Connects nominated temple teams and members to the separate ISKCON programs, seva, inquiry, publishing, and contribution workspace.'
        );
    }

    public function boot(): void
    {
    }

    public function isConfigured(): bool
    {
        return strlen($this->accessKey()) >= 32
            && $this->staffEndpoint() !== null
            && $this->memberEndpoint() !== null
            && $this->operationsLibraryPath() !== null
            && $this->nominatedIds('ISKCON_OPERATIONS_ADMIN_USER_IDS') !== [];
    }

    public function getConfigurationError(): ?string
    {
        if (strlen($this->accessKey()) < 32) {
            return dgettext('iskcon-temple-operations', 'The Temple Operations sign-on key is not configured.');
        }
        if ($this->staffEndpoint() === null || $this->memberEndpoint() === null) {
            return dgettext('iskcon-temple-operations', 'The Temple Operations addresses are not configured safely.');
        }
        if ($this->operationsLibraryPath() === null) {
            return dgettext('iskcon-temple-operations', 'The Temple Operations library is unavailable.');
        }
        if ($this->nominatedIds('ISKCON_OPERATIONS_ADMIN_USER_IDS') === []) {
            return dgettext('iskcon-temple-operations', 'No Temple Operations administrators have been nominated.');
        }
        return null;
    }

    public function canCurrentUserUseMemberPortal(): bool
    {
        if (!$this->isConfigured()) {
            return false;
        }
        try {
            $user = AuthenticationManager::getCurrentUser();
            return (int) $user->getId() > 0 && !$user->isEditSelfExclusive();
        } catch (Throwable) {
            return false;
        }
    }

    public function canCurrentUserUseStaffPortal(): bool
    {
        return array_intersect($this->currentUserRoles(), self::STAFF_ROLES) !== [];
    }

    /** @return string[] */
    public function currentUserRoles(): array
    {
        if (!$this->isConfigured()) {
            return [];
        }
        try {
            $userId = (int) AuthenticationManager::getCurrentUser()->getId();
        } catch (Throwable) {
            return [];
        }
        $roles = ['member'];
        $roleVariables = [
            'admin' => 'ISKCON_OPERATIONS_ADMIN_USER_IDS',
            'programs' => 'ISKCON_OPERATIONS_PROGRAM_USER_IDS',
            'volunteers' => 'ISKCON_OPERATIONS_VOLUNTEER_USER_IDS',
            'care' => 'ISKCON_OPERATIONS_CARE_USER_IDS',
            'finance' => 'ISKCON_OPERATIONS_FINANCE_USER_IDS',
            'publisher' => 'ISKCON_OPERATIONS_PUBLISHER_USER_IDS',
        ];
        foreach ($roleVariables as $role => $variable) {
            if (in_array($userId, $this->nominatedIds($variable), true)) {
                $roles[] = $role;
            }
        }
        if (in_array('admin', $roles, true)) {
            $roles = array_merge($roles, self::STAFF_ROLES);
        }
        return array_values(array_unique($roles));
    }

    public function getMenuItems(): array
    {
        if (!$this->isEnabled() || !$this->canCurrentUserUseMemberPortal()) {
            return [];
        }
        $items = [[
            'parent' => 'people',
            'label' => dgettext('iskcon-temple-operations', 'My temple'),
            'url' => 'plugins/iskcon-temple-operations/member',
            'icon' => 'fa-hands-praying',
        ]];
        if ($this->canCurrentUserUseStaffPortal()) {
            $items[] = [
                'parent' => 'people',
                'label' => dgettext('iskcon-temple-operations', 'Temple Operations'),
                'url' => 'plugins/iskcon-temple-operations/staff',
                'icon' => 'fa-gopuram',
            ];
        }
        return $items;
    }

    public function getHeadContent(): string
    {
        if (!$this->isEnabled()) {
            return '';
        }
        $root = rtrim(SystemURLs::getRootPath(), '/');
        return '<link rel="stylesheet" href="' . $root
            . '/plugins/community/iskcon-temple-operations/assets/iskcon-temple.css?v=1.1.0">';
    }

    public function getFooterContent(): string
    {
        if (!$this->isEnabled()) {
            return '';
        }
        $root = rtrim(SystemURLs::getRootPath(), '/');
        return '<script src="' . $root
            . '/plugins/community/iskcon-temple-operations/assets/iskcon-terminology.js?v=1.2.0" defer></script>';
    }

    public function staffEndpointUrl(): string
    {
        $endpoint = $this->staffEndpoint();
        if ($endpoint === null) {
            throw new RuntimeException('The Temple Operations staff address is unavailable.');
        }
        return $endpoint;
    }

    public function memberEndpointUrl(): string
    {
        $endpoint = $this->memberEndpoint();
        if ($endpoint === null) {
            throw new RuntimeException('The Temple Operations member address is unavailable.');
        }
        return $endpoint;
    }

    public function publicOperationsUrl(): string
    {
        $endpoint = $this->staffEndpointUrl();
        $parts = parse_url($endpoint);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            throw new RuntimeException('The Temple Operations public address is unavailable.');
        }
        $origin = strtolower((string) $parts['scheme']) . '://' . strtolower((string) $parts['host']);
        if (isset($parts['port'])) {
            $origin .= ':' . (int) $parts['port'];
        }
        return $origin . '/';
    }

    public function operationsLibraryPath(): ?string
    {
        $configured = trim((string) getenv('ISKCON_OPERATIONS_LIBRARY_PATH'));
        $sourceDirectory = realpath(__DIR__) ?: __DIR__;
        $candidates = array_filter([
            $configured,
            dirname($sourceDirectory, 3) . '/temple-operations/src',
            '/opt/iskcon/temple-operations',
        ]);
        foreach ($candidates as $candidate) {
            $resolved = realpath((string) $candidate);
            if (
                $resolved !== false
                && is_file($resolved . '/TempleOperations.php')
                && is_file($resolved . '/Templates.php')
            ) {
                return $resolved;
            }
        }
        return null;
    }

    public function operationsStoragePath(): string
    {
        $configured = trim((string) getenv('ISKCON_OPERATIONS_STORAGE_PATH'));
        if ($configured !== '') {
            return $configured;
        }
        $library = $this->operationsLibraryPath();
        if ($library === null) {
            throw new RuntimeException('The Temple Operations storage path is unavailable.');
        }
        return dirname($library, 3) . '/.local/temple-operations/events.jsonl';
    }

    public function allowCurrentMemberAction(string $scope, int $maximum, int $windowSeconds): bool
    {
        if (!$this->canCurrentUserUseMemberPortal() || preg_match('/^[a-z-]{3,40}$/', $scope) !== 1) {
            return false;
        }
        $path = dirname($this->operationsStoragePath()) . '/member-rate-limits.json';
        $identity = $this->currentIdentity();
        $limiter = new \Iskcon\TempleOperations\FileRateLimiter($path, $this->accessKey());
        return $limiter->allow($scope . '|' . (string) $identity['sub'], $maximum, $windowSeconds);
    }

    public function allowMobileMemberAction(string $scope, int $personId, int $maximum, int $windowSeconds): bool
    {
        if (preg_match('/^[a-z-]{3,40}$/', $scope) !== 1 || $personId < 1 || strlen($this->accessKey()) < 32) {
            return false;
        }
        $path = dirname($this->operationsStoragePath()) . '/member-rate-limits.json';
        $limiter = new \Iskcon\TempleOperations\FileRateLimiter($path, $this->accessKey());
        return $limiter->allow('mobile-' . $scope . '|' . $personId, $maximum, $windowSeconds);
    }

    public function mobileMemberTokenVerifier(): MobileMemberTokenVerifier
    {
        return new MobileMemberTokenVerifier(
            trim((string) getenv('ISKCON_MEMBER_API_ISSUER')),
            trim((string) getenv('ISKCON_MEMBER_API_AUDIENCE')),
            trim((string) getenv('ISKCON_MEMBER_API_PUBLIC_KEY_FILE')),
            trim((string) getenv('ISKCON_MEMBER_API_KEY_ID')),
            (string) (getenv('ISKCON_OPERATIONS_ENV') ?: 'development')
        );
    }

    /** @return string[] */
    public function mobileMemberAllowedOrigins(): array
    {
        $environment = (string) (getenv('ISKCON_OPERATIONS_ENV') ?: 'development');
        $origins = [];
        foreach (explode(',', (string) getenv('ISKCON_MEMBER_API_ALLOWED_ORIGINS')) as $candidate) {
            $candidate = rtrim(trim($candidate), '/');
            if ($candidate === '' || filter_var($candidate, FILTER_VALIDATE_URL) === false) {
                continue;
            }
            $parts = parse_url($candidate);
            if (!is_array($parts) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']) || ($parts['path'] ?? '') !== '') {
                continue;
            }
            $scheme = strtolower((string) ($parts['scheme'] ?? ''));
            $host = strtolower((string) ($parts['host'] ?? ''));
            $safe = $scheme === 'https' && $host !== '';
            if ($environment !== 'production') {
                $safe = $safe || ($scheme === 'http' && ($host === 'localhost' || $host === '127.0.0.1' || str_ends_with($host, '.ddev.site')));
            }
            if ($safe) {
                $origins[$candidate] = true;
            }
        }
        return array_keys($origins);
    }

    /** @return array<string, mixed> */
    public function currentIdentity(): array
    {
        $user = AuthenticationManager::getCurrentUser();
        return [
            'sub' => (string) $user->getId(),
            'name' => $user->getFullName(),
            'email' => $user->getEmail() ?? '',
            'roles' => $this->currentUserRoles(),
        ];
    }

    public function createAccessAssertion(bool $staff, ?int $now = null): string
    {
        if (!$this->canCurrentUserUseMemberPortal() || ($staff && !$this->canCurrentUserUseStaffPortal())) {
            throw new RuntimeException('The current user is not nominated for this Temple Operations area.');
        }
        $user = AuthenticationManager::getCurrentUser();
        $issuedAt = $now ?? time();
        $claims = [
            'v' => 1,
            'iss' => 'iskcon-round-rock-crm',
            'aud' => 'iskcon-temple-operations',
            'sub' => (string) $user->getId(),
            'name' => $user->getFullName(),
            'email' => $user->getEmail() ?? '',
            'roles' => $this->currentUserRoles(),
            'iat' => $issuedAt,
            'exp' => $issuedAt + 60,
            'jti' => bin2hex(random_bytes(16)),
        ];
        try {
            $payload = self::base64UrlEncode(json_encode($claims, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        } catch (JsonException $error) {
            throw new RuntimeException('Unable to prepare Temple Operations sign-on.', 0, $error);
        }
        $signature = self::base64UrlEncode(hash_hmac('sha256', $payload, $this->accessKey(), true));
        return $payload . '.' . $signature;
    }

    private function staffEndpoint(): ?string
    {
        return $this->safeEndpoint((string) getenv('ISKCON_OPERATIONS_STAFF_URL'), '/staff/sso');
    }

    private function memberEndpoint(): ?string
    {
        return $this->safeEndpoint((string) getenv('ISKCON_OPERATIONS_MEMBER_URL'), '/member/sso');
    }

    private function safeEndpoint(string $value, string $requiredPath): ?string
    {
        $value = trim($value);
        if ($value === '' || filter_var($value, FILTER_VALIDATE_URL) === false) {
            return null;
        }
        $parts = parse_url($value);
        if (!is_array($parts) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return null;
        }
        if (($parts['path'] ?? '') !== $requiredPath) {
            return null;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $environment = (string) (getenv('ISKCON_OPERATIONS_ENV') ?: 'development');
        if ($environment === 'production') {
            return $scheme === 'https' && $host !== '' ? $value : null;
        }
        $localHost = $host === 'localhost' || $host === '127.0.0.1' || str_ends_with($host, '.ddev.site');
        return ($scheme === 'https' || ($scheme === 'http' && $localHost)) ? $value : null;
    }

    /** @return int[] */
    private function nominatedIds(string $variable): array
    {
        $ids = [];
        foreach (explode(',', (string) getenv($variable)) as $candidate) {
            $candidate = trim($candidate);
            if (preg_match('/^[1-9][0-9]*$/', $candidate) === 1) {
                $ids[(int) $candidate] = true;
            }
        }
        return array_keys($ids);
    }

    private function accessKey(): string
    {
        $direct = trim((string) getenv('ISKCON_OPERATIONS_SSO_KEY'));
        $file = trim((string) getenv('ISKCON_OPERATIONS_SSO_KEY_FILE'));
        if ($direct !== '' && $file !== '') {
            return '';
        }
        if ($file === '') {
            return $direct;
        }
        if (!is_file($file) || !is_readable($file)) {
            return '';
        }
        $size = filesize($file);
        if (!is_int($size) || $size < 1 || $size > 8192) {
            return '';
        }
        return trim((string) file_get_contents($file));
    }

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
