<?php

declare(strict_types=1);

namespace ChurchCRM\Plugins\IskconIntakeReview;

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\Plugin\AbstractPlugin;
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
        return dgettext('iskcon-intake-review', 'ISKCON Website Signup Review');
    }

    public function getDescription(): string
    {
        return dgettext(
            'iskcon-intake-review',
            'Allows nominated ChurchCRM users to enter the private website-signup review workflow.'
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
            return dgettext('iskcon-intake-review', 'No website-signup reviewers have been nominated.');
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

    public function getMenuItems(): array
    {
        if (!$this->isEnabled() || !$this->canCurrentUserReview()) {
            return [];
        }

        return [[
            'parent' => 'people',
            'label' => dgettext('iskcon-intake-review', 'Website signups'),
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
            throw new RuntimeException('The current user is not nominated for website-signup review.');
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
        return (string) getenv('ISKCON_REVIEW_SSO_KEY');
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

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
