<?php

declare(strict_types=1);

namespace OCA\PaymosPayments\Service;

use InvalidArgumentException;
use OCA\PaymosPayments\AppInfo\Application;
use OCP\IAppConfig;

/**
 * Manages `paymos_payments` app settings through Nextcloud 29+ OCP\IAppConfig.
 *
 * Sensitive values (`api_secret`, `webhook_secret`) are persisted with
 * `lazy: false, sensitive: true` and are never returned in public settings
 * payloads or HTML templates. Validation is atomic: every field is checked
 * before any key is written or deleted.
 */
class ConfigService
{
    public const KEY_API_KEY = 'api_key';
    public const KEY_API_SECRET = 'api_secret';
    public const KEY_PROJECT_ID = 'project_id';
    public const KEY_WEBHOOK_SECRET = 'webhook_secret';
    public const KEY_BASE_URL = 'base_url';
    public const KEY_WEBHOOK_TOLERANCE = 'webhook_tolerance';

    public function __construct(
        private readonly IAppConfig $appConfig
    ) {
    }

    public function getApiKey(): string
    {
        return trim($this->appConfig->getValueString(Application::APP_ID, self::KEY_API_KEY, ''));
    }

    public function getApiSecret(): string
    {
        return trim($this->appConfig->getValueString(Application::APP_ID, self::KEY_API_SECRET, ''));
    }

    public function getProjectId(): string
    {
        return trim($this->appConfig->getValueString(Application::APP_ID, self::KEY_PROJECT_ID, ''));
    }

    public function getWebhookSecret(): string
    {
        return trim($this->appConfig->getValueString(Application::APP_ID, self::KEY_WEBHOOK_SECRET, ''));
    }

    public function getBaseUrl(): string
    {
        $stored = trim($this->appConfig->getValueString(Application::APP_ID, self::KEY_BASE_URL, ''));
        if ($stored === '') {
            return PaymosClient::DEFAULT_BASE_URL;
        }
        if (!PaymosClient::isValidBaseUrl($stored)) {
            throw new InvalidArgumentException('Stored Paymos base_url is invalid (must be a public https:// root URL).');
        }

        return rtrim($stored, '/');
    }

    public function getWebhookTolerance(): int
    {
        $stored = trim($this->appConfig->getValueString(
            Application::APP_ID,
            self::KEY_WEBHOOK_TOLERANCE,
            (string) PaymosClient::DEFAULT_WEBHOOK_TOLERANCE
        ));
        if ($stored === '') {
            return PaymosClient::DEFAULT_WEBHOOK_TOLERANCE;
        }

        $parsed = filter_var($stored, FILTER_VALIDATE_INT, [
            'options' => [
                'min_range' => 0,
                'max_range' => PaymosClient::MAX_WEBHOOK_TOLERANCE,
            ],
        ]);
        if ($parsed === false) {
            return PaymosClient::DEFAULT_WEBHOOK_TOLERANCE;
        }

        return $parsed;
    }

    /**
     * Atomically validate and persist admin settings.
     *
     * Every provided field is validated and staged before any write or delete runs,
     * ensuring a validation failure never partially overwrites existing credentials.
     * Blank `api_secret` / `webhook_secret` inputs preserve previously saved secrets
     * unless `clear_api_secret` / `clear_webhook_secret` is explicitly true.
     *
     * @param array<string, mixed> $input
     */
    public function saveSettings(array $input): void
    {
        /** @var array<string, array{value: string, sensitive: bool}> $writes */
        $writes = [];
        /** @var list<string> $deletes */
        $deletes = [];

        if (array_key_exists('api_key', $input)) {
            $apiKey = self::requireCleanString($input['api_key'], 'api_key');
            $writes[self::KEY_API_KEY] = ['value' => $apiKey, 'sensitive' => false];
        }

        if (array_key_exists('project_id', $input)) {
            $projectId = self::requireCleanString($input['project_id'], 'project_id');
            $writes[self::KEY_PROJECT_ID] = ['value' => $projectId, 'sensitive' => false];
        }

        $clearApiSecret = self::parseOptionalBool($input['clear_api_secret'] ?? null, 'clear_api_secret');
        if ($clearApiSecret) {
            $deletes[] = self::KEY_API_SECRET;
        } elseif (array_key_exists('api_secret', $input)) {
            $apiSecret = self::requireCleanString($input['api_secret'], 'api_secret');
            if ($apiSecret !== '') {
                $writes[self::KEY_API_SECRET] = ['value' => $apiSecret, 'sensitive' => true];
            }
        }

        $clearWebhookSecret = self::parseOptionalBool($input['clear_webhook_secret'] ?? null, 'clear_webhook_secret');
        if ($clearWebhookSecret) {
            $deletes[] = self::KEY_WEBHOOK_SECRET;
        } elseif (array_key_exists('webhook_secret', $input)) {
            $webhookSecret = self::requireCleanString($input['webhook_secret'], 'webhook_secret');
            if ($webhookSecret !== '') {
                $writes[self::KEY_WEBHOOK_SECRET] = ['value' => $webhookSecret, 'sensitive' => true];
            }
        }

        if (array_key_exists('base_url', $input)) {
            $rawBaseUrl = self::requireCleanString($input['base_url'], 'base_url');
            $resolvedBaseUrl = $rawBaseUrl === '' ? PaymosClient::DEFAULT_BASE_URL : $rawBaseUrl;
            if (!PaymosClient::isValidBaseUrl($resolvedBaseUrl)) {
                throw new InvalidArgumentException('base_url must be a valid public https:// root URL.');
            }
            $writes[self::KEY_BASE_URL] = ['value' => rtrim($resolvedBaseUrl, '/'), 'sensitive' => false];
        }

        if (array_key_exists('webhook_tolerance', $input) && $input['webhook_tolerance'] !== null && $input['webhook_tolerance'] !== '') {
            $tolerance = PaymosClient::parseBoundedInt(
                $input['webhook_tolerance'],
                'webhook_tolerance',
                0,
                PaymosClient::MAX_WEBHOOK_TOLERANCE
            );
            $writes[self::KEY_WEBHOOK_TOLERANCE] = ['value' => (string) $tolerance, 'sensitive' => false];
        }

        // Atomically enforce api_key vs whsec_live_/whsec_test_ environment prefix parity before mutating config.
        $effectiveApiKey = array_key_exists(self::KEY_API_KEY, $writes)
            ? $writes[self::KEY_API_KEY]['value']
            : $this->getApiKey();
        if (in_array(self::KEY_WEBHOOK_SECRET, $deletes, true)) {
            $effectiveWebhookSecret = '';
        } elseif (array_key_exists(self::KEY_WEBHOOK_SECRET, $writes)) {
            $effectiveWebhookSecret = $writes[self::KEY_WEBHOOK_SECRET]['value'];
        } else {
            $effectiveWebhookSecret = $this->getWebhookSecret();
        }
        if (PaymosClient::hasWebhookEnvironmentConflict($effectiveApiKey, $effectiveWebhookSecret)) {
            throw new InvalidArgumentException('webhook_secret environment prefix conflicts with api_key environment.');
        }

        foreach ($deletes as $key) {
            $this->appConfig->deleteKey(Application::APP_ID, $key);
        }

        foreach ($writes as $key => $entry) {
            $this->appConfig->setValueString(
                Application::APP_ID,
                $key,
                $entry['value'],
                lazy: false,
                sensitive: $entry['sensitive']
            );
        }
    }

    /**
     * Safe non-secret view of stored settings for admin UI templates and API responses.
     *
     * @return array{
     *     api_key: string,
     *     has_api_secret: bool,
     *     project_id: string,
     *     has_webhook_secret: bool,
     *     base_url: string,
     *     webhook_tolerance: int,
     *     environment: string
     * }
     */
    public function getPublicSettings(): array
    {
        $apiKey = $this->getApiKey();
        $environment = 'unconfigured';
        if (str_starts_with($apiKey, 'pk_test_') || str_starts_with($apiKey, 'rk_test_')) {
            $environment = 'sandbox';
        } elseif (str_starts_with($apiKey, 'pk_live_') || str_starts_with($apiKey, 'rk_live_')) {
            $environment = 'production';
        } elseif ($apiKey !== '') {
            $environment = 'custom';
        }

        $baseUrl = PaymosClient::DEFAULT_BASE_URL;
        $storedBaseUrl = trim($this->appConfig->getValueString(Application::APP_ID, self::KEY_BASE_URL, ''));
        if ($storedBaseUrl !== '' && PaymosClient::isValidBaseUrl($storedBaseUrl)) {
            $baseUrl = rtrim($storedBaseUrl, '/');
        }

        return [
            'api_key' => $apiKey,
            'has_api_secret' => $this->getApiSecret() !== '',
            'project_id' => $this->getProjectId(),
            'has_webhook_secret' => $this->getWebhookSecret() !== '',
            'base_url' => $baseUrl,
            'webhook_tolerance' => $this->getWebhookTolerance(),
            'environment' => $environment,
        ];
    }

    /**
     * Construct a configured PaymosClient from stored Nextcloud app settings.
     */
    public function createClient(?callable $transport = null, ?callable $clock = null): PaymosClient
    {
        return new PaymosClient(
            $this->getApiKey(),
            $this->getApiSecret(),
            $this->getProjectId(),
            $this->getWebhookSecret(),
            $this->getBaseUrl(),
            15,
            $transport,
            $clock
        );
    }

    private static function requireCleanString(mixed $value, string $field): string
    {
        if (!is_string($value)) {
            throw new InvalidArgumentException("{$field} must be a string.");
        }
        $trimmed = trim($value);
        if (preg_match('//u', $trimmed) !== 1) {
            throw new InvalidArgumentException("{$field} must be valid UTF-8.");
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1) {
            throw new InvalidArgumentException("{$field} must not contain control characters.");
        }

        return $trimmed;
    }

    private static function parseOptionalBool(mixed $value, string $field): bool
    {
        if ($value === null) {
            return false;
        }
        if (is_bool($value)) {
            return $value;
        }
        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if ($normalized === 'true' || $normalized === '1') {
                return true;
            }
            if ($normalized === 'false' || $normalized === '0' || $normalized === '') {
                return false;
            }
        }
        throw new InvalidArgumentException("{$field} must be a boolean.");
    }
}
