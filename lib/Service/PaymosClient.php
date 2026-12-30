<?php

declare(strict_types=1);

namespace OCA\PaymosPayments\Service;

use InvalidArgumentException;
use JsonException;
use RuntimeException;
use stdClass;

/**
 * Zero-external-dependency PHP 8.1+ Paymos Merchant API client and webhook verifier
 * for Nextcloud 29-31 (`paymos_payments`).
 *
 * Uses the single canonical endpoint https://api.paymos.io for both Sandbox
 * (`pk_test_*` / `rk_test_*`) and Production (`pk_live_*` / `rk_live_*`),
 * canonical HMAC-SHA256 request signing (`X-Request-Timestamp` and
 * `Authorization: HMAC-SHA256 {api_key}:{base64}`), and fail-closed dual-`v1`
 * `X-Webhook-Signature` verification (`t={unix},v1={hex}`).
 */
final class PaymosClient
{
    public const VERSION = '1.0.2';

    public const USER_AGENT = 'paymos-nextcloud/1.0.2';

    public const DEFAULT_BASE_URL = 'https://api.paymos.io';

    public const DEFAULT_WEBHOOK_TOLERANCE = 300;

    public const MAX_WEBHOOK_TOLERANCE = 86400;

    /** Maximum accepted incoming webhook body size (256 KiB). */
    public const MAX_WEBHOOK_BODY_BYTES = 262144;

    private const MAX_INT32 = 2147483647;

    /**
     * 4 accepted stablecoins (USDT, USDC, USD1, DAI) + 1 gold-backed asset (XAUT).
     *
     * @var list<string>
     */
    public const SUPPORTED_ASSETS = [
        'USDT',
        'USDC',
        'USD1',
        'DAI',
        'XAUT',
    ];

    /**
     * 13 mainnet networks supported for incoming deposits.
     *
     * @var list<string>
     */
    public const SUPPORTED_NETWORKS = [
        'TRC20',
        'ERC20',
        'BEP20',
        'POLYGON',
        'ARBITRUM',
        'OPTIMISM',
        'BASE',
        'TON',
        'AVAX',
        'SOL',
        'NEAR',
        'PLASMA',
        'SUI',
    ];

    /**
     * 11 mainnet networks supported for outgoing withdrawals (NEAR and SUI are deposit-only).
     *
     * @var list<string>
     */
    public const SUPPORTED_WITHDRAWAL_NETWORKS = [
        'TRC20',
        'ERC20',
        'BEP20',
        'POLYGON',
        'ARBITRUM',
        'OPTIMISM',
        'BASE',
        'TON',
        'AVAX',
        'SOL',
        'PLASMA',
    ];

    /**
     * Server-calculated refund modes accepted by POST /v1/refunds.
     *
     * @var list<string>
     */
    public const SUPPORTED_REFUND_MODES = [
        'full',
        'overpayment',
    ];

    private string $apiKey;
    private string $apiSecret;
    private string $projectId;
    private string $webhookSecret;
    private string $baseUrl;
    private int $timeoutSeconds;
    private int $lastStatusCode = 0;

    /** @var callable|null */
    private $transport;

    /** @var callable|null */
    private $clock;

    /**
     * @param callable|null $transport Optional HTTP transport for testing:
     *                                 fn(string $method, string $url, array<string, string> $headers, string $body): array{status:int, body:string}
     * @param callable|null $clock     Optional Unix-seconds clock returning int.
     */
    public function __construct(
        string $apiKey = '',
        string $apiSecret = '',
        string $projectId = '',
        string $webhookSecret = '',
        string $baseUrl = self::DEFAULT_BASE_URL,
        int $timeoutSeconds = 15,
        ?callable $transport = null,
        ?callable $clock = null
    ) {
        self::assertSafeHeaderToken($apiKey, 'apiKey');

        $this->apiKey = trim($apiKey);
        $this->apiSecret = trim($apiSecret);
        $this->projectId = trim($projectId);
        $this->webhookSecret = trim($webhookSecret);
        $this->baseUrl = self::normalizeBaseUrl($baseUrl);
        $this->timeoutSeconds = max(5, min(60, $timeoutSeconds));
        $this->transport = $transport;
        $this->clock = $clock;
    }

    public function getBaseUrl(): string
    {
        return $this->baseUrl;
    }

    public function hasWebhookSecret(): bool
    {
        return $this->webhookSecret !== '';
    }

    /**
     * Infer expected is_test flag from a Paymos API key prefix (pk_live_/rk_live_ -> false, pk_test_/rk_test_ -> true).
     */
    public static function inferApiKeyIsTest(?string $apiKey): ?bool
    {
        if (!is_string($apiKey)) {
            return null;
        }
        $trimmed = trim($apiKey);
        if (str_starts_with($trimmed, 'pk_live_') || str_starts_with($trimmed, 'rk_live_')) {
            return false;
        }
        if (str_starts_with($trimmed, 'pk_test_') || str_starts_with($trimmed, 'rk_test_')) {
            return true;
        }

        return null;
    }

    /**
     * Infer expected is_test flag from an explicit webhook signing secret prefix (whsec_live_ -> false, whsec_test_ -> true).
     */
    public static function inferWebhookSecretIsTest(?string $secret): ?bool
    {
        if (!is_string($secret)) {
            return null;
        }
        $trimmed = trim($secret);
        if (str_starts_with($trimmed, 'whsec_live_')) {
            return false;
        }
        if (str_starts_with($trimmed, 'whsec_test_')) {
            return true;
        }

        return null;
    }

    /**
     * Return true when configured api_key and explicit whsec_live_/whsec_test_ webhook_secret
     * target conflicting Paymos environments.
     */
    public static function hasWebhookEnvironmentConflict(?string $apiKey, ?string $webhookSecret): bool
    {
        $apiKeyIsTest = self::inferApiKeyIsTest($apiKey);
        $webhookSecretIsTest = self::inferWebhookSecretIsTest($webhookSecret);

        return $apiKeyIsTest !== null
            && $webhookSecretIsTest !== null
            && $apiKeyIsTest !== $webhookSecretIsTest;
    }

    /**
     * Validate webhook environment parity across configured apiKey, webhookSecret prefix,
     * and strict boolean data.is_test.
     *
     * @param array<string, mixed> $payload
     */
    public static function isWebhookEnvironmentValid(
        array $payload,
        ?string $apiKey,
        ?string $webhookSecret
    ): bool {
        if (self::hasWebhookEnvironmentConflict($apiKey, $webhookSecret)) {
            return false;
        }

        $expectedIsTest = self::inferApiKeyIsTest($apiKey) ?? self::inferWebhookSecretIsTest($webhookSecret);
        if ($expectedIsTest === null) {
            return true;
        }

        $data = $payload['data'] ?? null;

        return is_array($data)
            && array_key_exists('is_test', $data)
            && is_bool($data['is_test'])
            && $data['is_test'] === $expectedIsTest;
    }

    public function getLastStatusCode(): int
    {
        return $this->lastStatusCode;
    }

    /**
     * Strictly validate a Paymos API base URL.
     *
     * Requires https:// scheme, a public DNS host or public IP literal, no userinfo,
     * no query string or fragment, and root path only (empty or "/"). Rejects cleartext
     * http://, localhost, leading/trailing/repeated dots, single-label hostnames,
     * bracketed non-IPv6 hosts, and loopback/private/link-local/reserved IP ranges.
     */
    public static function isValidBaseUrl(string $url): bool
    {
        $trimmed = trim($url);
        if ($trimmed === '' || preg_match('/[\x00-\x1F\x7F\s]/', $trimmed) === 1) {
            return false;
        }

        $parsed = parse_url($trimmed);
        if (!is_array($parsed)) {
            return false;
        }

        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        if ($scheme !== 'https') {
            return false;
        }

        if (isset($parsed['user']) || isset($parsed['pass'])) {
            return false;
        }

        if (isset($parsed['query']) || isset($parsed['fragment'])) {
            return false;
        }

        $path = (string) ($parsed['path'] ?? '');
        if ($path !== '' && $path !== '/') {
            return false;
        }

        if (isset($parsed['port'])) {
            $port = (int) $parsed['port'];
            if ($port < 1 || $port > 65535) {
                return false;
            }
        }

        $rawHost = (string) ($parsed['host'] ?? '');
        if ($rawHost === '') {
            return false;
        }

        // Strict bracketed IPv6 literal handling: brackets are valid ONLY around IPv6 addresses.
        if (str_contains($rawHost, '[') || str_contains($rawHost, ']')) {
            if (!str_starts_with($rawHost, '[') || !str_ends_with($rawHost, ']')) {
                return false;
            }
            $ipv6 = substr($rawHost, 1, -1);
            if ($ipv6 === '' || !str_contains($ipv6, ':')) {
                return false;
            }

            return self::isPublicIpAddress($ipv6, true);
        }

        // Unbracketed colons are invalid in RFC 3986 URL hosts.
        if (str_contains($rawHost, ':')) {
            return false;
        }

        // Reject leading dot, trailing dot, or consecutive dots.
        if (
            str_starts_with($rawHost, '.')
            || str_ends_with($rawHost, '.')
            || str_contains($rawHost, '..')
        ) {
            return false;
        }

        $host = strtolower($rawHost);

        // IPv4 literal.
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return self::isPublicIpAddress($host, false);
        }

        // Reject localhost and reserved local/internal suffixes.
        if (
            $host === 'localhost'
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal')
            || str_ends_with($host, '.home.arpa')
        ) {
            return false;
        }

        // Require multi-label FQDN with valid ICANN alphabetic or punycode TLD.
        if (strlen($host) > 253 || !str_contains($host, '.')) {
            return false;
        }

        $labels = explode('.', $host);
        foreach ($labels as $label) {
            if (preg_match('/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/', $label) !== 1) {
                return false;
            }
        }

        $tld = $labels[count($labels) - 1];

        return preg_match('/\A(?:[a-z]{2,63}|xn--[a-z0-9-]{1,59})\z/', $tld) === 1;
    }

    /**
     * Normalize a decimal amount without relying on floating-point rounding.
     *
     * Accepts string, int, or finite float only (rejects booleans, arrays, objects,
     * INF/-INF/NAN, scientific strings, and values exceeding 20 integer digits or
     * 18 fractional digits). By default requires a strictly positive value; pass
     * $allowZero = true for non-negative line-item unit amounts (e.g. "0.00").
     */
    public static function formatAmount(mixed $amount, bool $allowZero = false): string
    {
        if (is_bool($amount) || (!is_string($amount) && !is_int($amount) && !is_float($amount))) {
            throw new InvalidArgumentException('Invalid Paymos decimal amount: expected string, int, or finite float.');
        }

        if (is_float($amount)) {
            if (!is_finite($amount)) {
                throw new InvalidArgumentException('Invalid Paymos decimal amount: non-finite float.');
            }
            if ($amount < 0.0) {
                throw new InvalidArgumentException('Invalid Paymos decimal amount: negative value.');
            }
            $raw = (string) $amount;
            if (stripos($raw, 'e') !== false) {
                if ($amount >= 1.0) {
                    throw new InvalidArgumentException("Invalid Paymos decimal amount: {$raw}");
                }
                $raw = rtrim(rtrim(sprintf('%.18F', $amount), '0'), '.');
            }
        } elseif (is_int($amount)) {
            if ($amount < 0) {
                throw new InvalidArgumentException('Invalid Paymos decimal amount: negative value.');
            }
            $raw = (string) $amount;
        } else {
            $raw = trim($amount);
        }

        if (preg_match('/\A\d{1,20}(\.\d{1,18})?\z/', $raw) !== 1) {
            throw new InvalidArgumentException("Invalid Paymos decimal amount: {$raw}");
        }

        $normalized = ltrim($raw, '0');
        if ($normalized === '' || str_starts_with($normalized, '.')) {
            $normalized = '0' . $normalized;
        }
        if (str_contains($normalized, '.')) {
            $normalized = rtrim(rtrim($normalized, '0'), '.');
        }

        $intPart = explode('.', $normalized, 2)[0];
        if (strlen($intPart) > 20) {
            throw new InvalidArgumentException("Invalid Paymos decimal amount (exceeds 20 integer digits): {$raw}");
        }

        if (!$allowZero && preg_match('/[1-9]/', $normalized) !== 1) {
            throw new InvalidArgumentException('Paymos amount must be strictly positive.');
        }

        return $normalized;
    }

    /**
     * Build a canonical RFC 3986 query string with sorted keys and sorted repeated values.
     *
     * @param array<string, scalar|list<scalar>|null> $params
     */
    public static function buildCanonicalQuery(array $params): string
    {
        if ($params === []) {
            return '';
        }

        $filtered = [];
        foreach ($params as $key => $value) {
            if ($value === null) {
                continue;
            }
            $strKey = (string) $key;
            if (is_array($value)) {
                $items = [];
                foreach ($value as $item) {
                    if ($item !== null) {
                        $items[] = is_bool($item) ? ($item ? 'true' : 'false') : (string) $item;
                    }
                }
                if ($items !== []) {
                    sort($items, SORT_STRING);
                    $filtered[$strKey] = $items;
                }
            } else {
                $filtered[$strKey] = [is_bool($value) ? ($value ? 'true' : 'false') : (string) $value];
            }
        }

        if ($filtered === []) {
            return '';
        }

        ksort($filtered, SORT_STRING);
        $pairs = [];
        foreach ($filtered as $key => $values) {
            $encodedKey = rawurlencode($key);
            foreach ($values as $val) {
                $pairs[] = $encodedKey . '=' . rawurlencode($val);
            }
        }

        return '?' . implode('&', $pairs);
    }

    /**
     * Construct the canonical Paymos string-to-sign:
     *   "{timestamp}\n{METHOD}\n{path}\n{query}\n{body_hash}"
     *
     * When the body is empty, body_hash MUST be "" (empty string, never sha256("")).
     */
    public static function stringToSign(
        string $timestamp,
        string $method,
        string $path,
        string $query = '',
        string $body = ''
    ): string {
        $bodyHash = $body === '' ? '' : hash('sha256', $body);

        return $timestamp . "\n" . strtoupper($method) . "\n" . $path . "\n" . $query . "\n" . $bodyHash;
    }

    /**
     * Compute the base64 HMAC-SHA256 signature for a Paymos Merchant API request.
     */
    public static function signRequest(
        string $apiSecret,
        string $timestamp,
        string $method,
        string $path,
        string $query = '',
        string $body = ''
    ): string {
        $stringToSign = self::stringToSign($timestamp, $method, $path, $query, $body);

        return base64_encode(hash_hmac('sha256', $stringToSign, $apiSecret, true));
    }

    /**
     * Build the canonical Paymos Authorization header value:
     *   "HMAC-SHA256 {api_key}:{base64_signature}"
     */
    public static function authorizationHeader(
        string $apiKey,
        string $apiSecret,
        string $timestamp,
        string $method,
        string $path,
        string $query = '',
        string $body = ''
    ): string {
        self::assertSafeHeaderToken($apiKey, 'apiKey');
        $signature = self::signRequest($apiSecret, $timestamp, $method, $path, $query, $body);

        return "HMAC-SHA256 {$apiKey}:{$signature}";
    }

    /**
     * Create a hosted Paymos checkout invoice via POST /v1/invoices.
     *
     * Fiat-priced invoices omit `network` so the payer selects asset and network on checkout.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function createInvoice(array $params): array
    {
        $rawProjectId = $params['project_id'] ?? $this->projectId;
        if (!is_string($rawProjectId)) {
            throw new InvalidArgumentException('project_id must be a string.');
        }
        $projectId = trim($rawProjectId);
        if ($this->apiKey === '' || $this->apiSecret === '' || $projectId === '') {
            throw new InvalidArgumentException('PaymosClient requires non-empty apiKey, apiSecret, and projectId.');
        }

        if (!array_key_exists('amount', $params)) {
            throw new InvalidArgumentException('Invoice amount is required.');
        }
        $amount = self::formatAmount($params['amount']);

        $rawCurrency = array_key_exists('currency', $params) && $params['currency'] !== null
            ? $params['currency']
            : 'USD';
        if (!is_string($rawCurrency)) {
            throw new InvalidArgumentException('currency must be a string.');
        }
        $currency = self::normalizeCurrency($rawCurrency);

        $rawExternalOrderId = array_key_exists('external_order_id', $params)
            ? $params['external_order_id']
            : ($params['externalOrderId'] ?? null);
        if (!is_string($rawExternalOrderId)) {
            throw new InvalidArgumentException('external_order_id is required and must be a string (1-128 UTF-16 code units).');
        }
        $externalOrderId = trim($rawExternalOrderId);
        self::assertValidUtf8($externalOrderId, 'external_order_id');
        $orderIdUtf16Len = self::utf16Length($externalOrderId);
        if ($orderIdUtf16Len < 1 || $orderIdUtf16Len > 128) {
            throw new InvalidArgumentException('external_order_id is required (1-128 UTF-16 code units).');
        }

        $payload = [
            'project_id' => $projectId,
            'amount' => $amount,
            'currency' => $currency,
            'external_order_id' => $externalOrderId,
        ];

        // Fiat-priced invoices MUST omit `network`; only crypto-denominated invoices may pin a deposit network.
        if (array_key_exists('network', $params) && $params['network'] !== null) {
            if (!is_string($params['network'])) {
                throw new InvalidArgumentException('network must be a string.');
            }
            $trimmedNetwork = trim($params['network']);
            $isCryptoAsset = in_array($currency, self::SUPPORTED_ASSETS, true);
            if ($isCryptoAsset && $trimmedNetwork !== '') {
                $network = strtoupper($trimmedNetwork);
                if (!in_array($network, self::SUPPORTED_NETWORKS, true)) {
                    throw new InvalidArgumentException("Unsupported Paymos deposit network: {$network}");
                }
                $payload['network'] = $network;
            }
        }

        if (array_key_exists('client_id', $params) && $params['client_id'] !== null) {
            if (!is_string($params['client_id'])) {
                throw new InvalidArgumentException('client_id must be a string.');
            }
            $clientId = trim($params['client_id']);
            if ($clientId !== '') {
                self::assertValidUtf8($clientId, 'client_id');
                $payload['client_id'] = self::safeSubstr($clientId, 200);
            }
        }

        if (array_key_exists('customer_fee_percent', $params) && $params['customer_fee_percent'] !== null && $params['customer_fee_percent'] !== '') {
            $payload['customer_fee_percent'] = self::parseBoundedInt(
                $params['customer_fee_percent'],
                'customer_fee_percent',
                0,
                100
            );
        }

        if (array_key_exists('products', $params) && $params['products'] !== null) {
            if (!is_array($params['products'])) {
                throw new InvalidArgumentException('products must be a list of product items.');
            }
            if ($params['products'] !== []) {
                if (count($params['products']) > 50) {
                    throw new InvalidArgumentException('Invoice products list cannot exceed 50 items.');
                }
                $sanitizedProducts = [];
                foreach ($params['products'] as $item) {
                    if (!is_array($item)) {
                        throw new InvalidArgumentException('Each invoice product item must be an array.');
                    }
                    if (!isset($item['title']) || !is_string($item['title'])) {
                        throw new InvalidArgumentException('Each invoice product item requires a non-empty string title.');
                    }
                    $title = trim($item['title']);
                    self::assertValidUtf8($title, 'products[].title');
                    if ($title === '') {
                        throw new InvalidArgumentException('Each invoice product item requires a non-empty string title.');
                    }

                    $quantity = self::parseBoundedInt(
                        $item['quantity'] ?? null,
                        'products[].quantity',
                        1,
                        self::MAX_INT32
                    );

                    if (!array_key_exists('unit_amount', $item)) {
                        throw new InvalidArgumentException('Each invoice product item requires unit_amount.');
                    }
                    $unitAmount = self::formatAmount($item['unit_amount'], true);

                    $cleanItem = [
                        'title' => self::safeSubstr($title, 200),
                        'quantity' => $quantity,
                        'unit_amount' => $unitAmount,
                    ];

                    if (array_key_exists('description', $item) && $item['description'] !== null) {
                        if (!is_string($item['description'])) {
                            throw new InvalidArgumentException('products[].description must be a string.');
                        }
                        $description = trim($item['description']);
                        if ($description !== '') {
                            self::assertValidUtf8($description, 'products[].description');
                            $cleanItem['description'] = self::safeSubstr($description, 2000);
                        }
                    }

                    $sanitizedProducts[] = $cleanItem;
                }
                $payload['products'] = $sanitizedProducts;
            }
        }

        $response = $this->request('POST', '/v1/invoices', $payload);
        $invoiceId = is_string($response['invoice_id'] ?? null) ? $response['invoice_id'] : '';
        $paymentUrl = is_string($response['payment_url'] ?? null) ? $response['payment_url'] : '';
        if ($invoiceId === '' || $paymentUrl === '') {
            throw new RuntimeException('Paymos createInvoice returned incomplete response (missing invoice_id or payment_url).');
        }

        return $response;
    }

    /**
     * List invoices via GET /v1/invoices with canonical sorted query parameters.
     *
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function listInvoices(array $filters = []): array
    {
        $this->assertAuthConfigured();

        $queryParams = [];
        foreach (['project_id', 'external_order_id', 'cursor', 'created_from', 'created_to'] as $key) {
            if (array_key_exists($key, $filters) && $filters[$key] !== null) {
                if (!is_string($filters[$key])) {
                    throw new InvalidArgumentException("Filter {$key} must be a string.");
                }
                $trimmed = trim($filters[$key]);
                if ($trimmed !== '') {
                    self::assertValidUtf8($trimmed, $key);
                    $queryParams[$key] = $trimmed;
                }
            }
        }

        if (array_key_exists('status', $filters) && $filters['status'] !== null) {
            if (is_string($filters['status'])) {
                $trimmedStatus = trim($filters['status']);
                if ($trimmedStatus !== '') {
                    self::assertValidUtf8($trimmedStatus, 'status');
                    $queryParams['status'] = $trimmedStatus;
                }
            } elseif (is_array($filters['status'])) {
                $statuses = [];
                foreach ($filters['status'] as $statusItem) {
                    if (!is_string($statusItem)) {
                        throw new InvalidArgumentException('Each status filter entry must be a string.');
                    }
                    $trimmedItem = trim($statusItem);
                    if ($trimmedItem !== '') {
                        self::assertValidUtf8($trimmedItem, 'status');
                        $statuses[] = $trimmedItem;
                    }
                }
                if ($statuses !== []) {
                    $queryParams['status'] = $statuses;
                }
            } else {
                throw new InvalidArgumentException('Filter status must be a string or list of strings.');
            }
        }

        if (array_key_exists('limit', $filters) && $filters['limit'] !== null && $filters['limit'] !== '') {
            $queryParams['limit'] = self::parseBoundedInt($filters['limit'], 'limit', 1, 100);
        }

        $query = self::buildCanonicalQuery($queryParams);

        return $this->request('GET', '/v1/invoices', null, $query);
    }

    /**
     * Retrieve an invoice snapshot via GET /v1/invoices/{id}.
     *
     * @return array<string, mixed>
     */
    public function getInvoice(string $invoiceId): array
    {
        $this->assertAuthConfigured();
        $cleanId = self::validateResourceId($invoiceId, 'invoiceId');

        return $this->request('GET', '/v1/invoices/' . rawurlencode($cleanId), null);
    }

    /**
     * Cancel an open invoice via POST /v1/invoices/{id}/cancel.
     *
     * Requires a non-empty valid UTF-8 cancellation reason (1-500 UTF-16 code units).
     *
     * @return array<string, mixed>
     */
    public function cancelInvoice(string $invoiceId, string $reason): array
    {
        $this->assertAuthConfigured();
        $cleanId = self::validateResourceId($invoiceId, 'invoiceId');
        self::assertValidUtf8($reason, 'reason');
        $cleanReason = trim($reason);
        $length = self::utf16Length($cleanReason);
        if ($length < 1 || $length > 500) {
            throw new InvalidArgumentException('Invoice cancel requires a non-empty reason (1-500 UTF-16 code units).');
        }

        return $this->request('POST', '/v1/invoices/' . rawurlencode($cleanId) . '/cancel', [
            'reason' => $cleanReason,
        ]);
    }

    /**
     * Create a server-calculated full or overpayment refund via POST /v1/refunds.
     *
     * Refund amount, currency, network, and destination address are calculated server-side
     * from the first saved invoice deposit and are never sent in the request body.
     * `external_order_id` is required for idempotency (1-200 UTF-16 code units).
     *
     * @return array<string, mixed>
     */
    public function createRefund(string $invoiceId, string $mode, string $externalOrderId): array
    {
        $this->assertAuthConfigured();
        $cleanInvoiceId = self::validateResourceId($invoiceId, 'invoiceId');
        $cleanMode = strtolower(trim($mode));
        if (!in_array($cleanMode, self::SUPPORTED_REFUND_MODES, true)) {
            throw new InvalidArgumentException('Refund mode must be "full" or "overpayment".');
        }

        self::assertValidUtf8($externalOrderId, 'external_order_id');
        $cleanOrderId = trim($externalOrderId);
        $orderIdLen = self::utf16Length($cleanOrderId);
        if ($orderIdLen < 1 || $orderIdLen > 200) {
            throw new InvalidArgumentException('Refund external_order_id is required (1-200 UTF-16 code units).');
        }

        return $this->request('POST', '/v1/refunds', [
            'invoice_id' => $cleanInvoiceId,
            'mode' => $cleanMode,
            'external_order_id' => $cleanOrderId,
        ]);
    }

    /**
     * Generate a canonical X-Webhook-Signature header value ("t={unix},v1={hex}").
     */
    public function signWebhook(string $rawBody, ?int $timestamp = null, ?string $secret = null): string
    {
        $effectiveSecret = trim($secret ?? $this->webhookSecret);
        if ($effectiveSecret === '') {
            throw new InvalidArgumentException('A non-empty webhookSecret is required to sign a webhook.');
        }

        $ts = $timestamp ?? $this->now();
        $digest = hash_hmac('sha256', "{$ts}.{$rawBody}", $effectiveSecret);

        return "t={$ts},v1={$digest}";
    }

    /**
     * Verify a Paymos X-Webhook-Signature header ("t={unix},v1={hex}") with dual-v1
     * secret rotation support, constant-time comparison, and bounded replay window (0..86400s).
     *
     * Fails closed on missing/empty secret, missing/malformed/duplicate timestamp,
     * invalid timestamp integer, or signature mismatch.
     */
    public function verifyWebhook(
        string $rawBody,
        string $signatureHeader,
        int $toleranceSeconds = self::DEFAULT_WEBHOOK_TOLERANCE,
        ?int $now = null,
        ?string $secret = null
    ): bool {
        if ($toleranceSeconds < 0 || $toleranceSeconds > self::MAX_WEBHOOK_TOLERANCE) {
            throw new InvalidArgumentException('Webhook toleranceSeconds must be between 0 and 86400.');
        }

        $effectiveSecret = trim($secret ?? $this->webhookSecret);
        $header = trim($signatureHeader);
        if ($effectiveSecret === '' || $header === '') {
            return false;
        }

        $timestamp = null;
        $timestampCount = 0;
        $signatures = [];

        foreach (explode(',', $header) as $rawPart) {
            $part = trim($rawPart);
            if ($part === '' || !str_contains($part, '=')) {
                return false;
            }
            [$rawKey, $rawVal] = explode('=', $part, 2);
            $key = trim($rawKey);
            $value = trim($rawVal);
            if ($key === '' || $value === '') {
                return false;
            }

            if ($key === 't') {
                if (!ctype_digit($value)) {
                    return false;
                }
                $parsedTs = filter_var($value, FILTER_VALIDATE_INT, [
                    'options' => ['min_range' => 0],
                ]);
                if ($parsedTs === false) {
                    return false;
                }
                $timestamp = $parsedTs;
                $timestampCount++;
            } elseif ($key === 'v1') {
                if (preg_match('/\A[a-fA-F0-9]{64}\z/', $value) !== 1) {
                    return false;
                }
                $signatures[] = strtolower($value);
            }
        }

        if ($timestamp === null || $timestampCount !== 1 || $signatures === []) {
            return false;
        }

        $current = $now ?? $this->now();
        if (abs($current - $timestamp) > $toleranceSeconds) {
            return false;
        }

        $expected = hash_hmac('sha256', "{$timestamp}.{$rawBody}", $effectiveSecret);
        foreach ($signatures as $candidate) {
            if (hash_equals($expected, $candidate)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Verify a webhook signature and decode its JSON object payload.
     *
     * Accepts valid JSON objects (including `{}` and `{"0":"a"}`) and rejects JSON arrays
     * (`[]`, `[1,2]`) and JSON scalars.
     *
     * @return array<string, mixed>
     */
    public function parseWebhookEvent(
        string $rawBody,
        string $signatureHeader,
        int $toleranceSeconds = self::DEFAULT_WEBHOOK_TOLERANCE,
        ?int $now = null,
        ?string $secret = null
    ): array {
        if (!$this->verifyWebhook($rawBody, $signatureHeader, $toleranceSeconds, $now, $secret)) {
            throw new RuntimeException('Invalid Paymos webhook signature.');
        }

        return self::decodeJsonObject($rawBody, 'Invalid Paymos webhook JSON payload.');
    }

    /**
     * Decode a strict JSON object (`stdClass`), accepting `{}` and `{"0":"a"}`
     * while rejecting JSON arrays (`[]`, `[1,2]`) and scalar JSON values.
     *
     * @return array<mixed>
     */
    public static function decodeJsonObject(string $rawJson, string $errorMessage = 'Invalid JSON object payload.'): array
    {
        $asObject = json_decode($rawJson, false);
        if (json_last_error() !== JSON_ERROR_NONE || !($asObject instanceof stdClass)) {
            throw new RuntimeException($errorMessage);
        }

        $decoded = json_decode($rawJson, true);
        if (!is_array($decoded)) {
            throw new RuntimeException($errorMessage);
        }

        return $decoded;
    }

    /**
     * Strictly parse a bounded integer from int or integer string, rejecting booleans,
     * floats, arrays, objects, and out-of-range values.
     */
    public static function parseBoundedInt(mixed $value, string $field, int $min, int $max): int
    {
        if (is_bool($value) || is_float($value) || (!is_int($value) && !is_string($value))) {
            throw new InvalidArgumentException("{$field} must be an integer between {$min} and {$max}.");
        }

        if (is_int($value)) {
            if ($value < $min || $value > $max) {
                throw new InvalidArgumentException("{$field} must be an integer between {$min} and {$max}.");
            }

            return $value;
        }

        $trimmed = trim($value);
        if (preg_match('/\A[+-]?\d+\z/', $trimmed) !== 1) {
            throw new InvalidArgumentException("{$field} must be an integer between {$min} and {$max}.");
        }

        $parsed = filter_var($trimmed, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => $min, 'max_range' => $max],
        ]);
        if ($parsed === false) {
            throw new InvalidArgumentException("{$field} must be an integer between {$min} and {$max}.");
        }

        return $parsed;
    }

    /**
     * Safe UTF-8 substring helper that works whether ext-mbstring is loaded or not.
     */
    public static function safeSubstr(string $value, int $maxLength): string
    {
        if ($maxLength <= 0 || $value === '') {
            return '';
        }
        if (function_exists('mb_substr')) {
            return mb_substr($value, 0, $maxLength, 'UTF-8');
        }
        if ($maxLength <= 65535 && preg_match('/^.{0,' . $maxLength . '}/us', $value, $matches) === 1) {
            return $matches[0];
        }

        return substr($value, 0, $maxLength);
    }

    /**
     * Compute UTF-16 code unit length matching .NET/JavaScript string length semantics.
     */
    public static function utf16Length(string $value): int
    {
        self::assertValidUtf8($value, 'value');
        $characters = preg_match_all('/./us', $value);
        $surrogatePairs = preg_match_all('/[\x{10000}-\x{10FFFF}]/u', $value);
        if ($characters === false || $surrogatePairs === false) {
            throw new InvalidArgumentException('Invalid UTF-8 string.');
        }

        return $characters + $surrogatePairs;
    }

    private function assertAuthConfigured(): void
    {
        if ($this->apiKey === '' || $this->apiSecret === '') {
            throw new InvalidArgumentException('PaymosClient requires non-empty apiKey and apiSecret.');
        }
    }

    private function now(): int
    {
        if ($this->clock !== null) {
            return (int) ($this->clock)();
        }

        return time();
    }

    private static function assertSafeHeaderToken(string $value, string $field): void
    {
        if (preg_match('/[\r\n\0]/', $value) === 1) {
            throw new InvalidArgumentException("{$field} must not contain CR, LF, or NUL bytes.");
        }
    }

    private static function assertValidUtf8(string $value, string $field): void
    {
        if (preg_match('//u', $value) !== 1) {
            throw new InvalidArgumentException("{$field} must be valid UTF-8.");
        }
    }

    private static function normalizeBaseUrl(string $baseUrl): string
    {
        $trimmed = trim($baseUrl);
        if ($trimmed === '') {
            return self::DEFAULT_BASE_URL;
        }
        if (!self::isValidBaseUrl($trimmed)) {
            throw new InvalidArgumentException("Invalid Paymos baseUrl (must be a public https:// root URL): {$baseUrl}");
        }

        return rtrim($trimmed, '/');
    }

    private static function isPublicIpAddress(string $ip, bool $expectIpv6): bool
    {
        $familyFlag = $expectIpv6 ? FILTER_FLAG_IPV6 : FILTER_FLAG_IPV4;
        if (filter_var($ip, FILTER_VALIDATE_IP, $familyFlag) === false) {
            return false;
        }

        $packed = @inet_pton($ip);
        if ($packed === false) {
            return false;
        }

        if (!$expectIpv6) {
            if (strlen($packed) !== 4) {
                return false;
            }
            $octets = unpack('C4', $packed);
            if ($octets === false) {
                return false;
            }
            [$a, $b, $c] = array_values($octets);

            if (
                $a === 0
                || $a === 10
                || ($a === 100 && $b >= 64 && $b <= 127)
                || $a === 127
                || ($a === 169 && $b === 254)
                || ($a === 172 && $b >= 16 && $b <= 31)
                || ($a === 192 && $b === 0 && $c === 0)
                || ($a === 192 && $b === 0 && $c === 2)
                || ($a === 192 && $b === 168)
                || ($a === 198 && ($b === 18 || $b === 19))
                || ($a === 198 && $b === 51 && $c === 100)
                || ($a === 203 && $b === 0 && $c === 113)
                || $a >= 224
            ) {
                return false;
            }

            return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }

        if (strlen($packed) !== 16) {
            return false;
        }

        $b0 = ord($packed[0]);
        $b1 = ord($packed[1]);
        $b2 = ord($packed[2]);
        $b3 = ord($packed[3]);
        $b4 = ord($packed[4]);
        $b5 = ord($packed[5]);

        // Allow ONLY global unicast 2000::/3 (automatically rejects ::/96, ::ffff:0:0/96,
        // NAT64 64:ff9b::/96, discard 100::/64, ULA fc00::/7, link-local fe80::/10,
        // site-local fec0::/10, multicast ff00::/8, etc.).
        if (($b0 & 0xE0) !== 0x20) {
            return false;
        }

        // Reject Teredo 2001::/32
        if ($b0 === 0x20 && $b1 === 0x01 && $b2 === 0x00 && $b3 === 0x00) {
            return false;
        }

        // Reject Benchmarking 2001:2::/48
        if ($b0 === 0x20 && $b1 === 0x01 && $b2 === 0x00 && $b3 === 0x02 && $b4 === 0x00 && $b5 === 0x00) {
            return false;
        }

        // Reject Documentation 2001:db8::/32
        if ($b0 === 0x20 && $b1 === 0x01 && $b2 === 0x0D && $b3 === 0xB8) {
            return false;
        }

        // Reject 6to4 2002::/16
        if ($b0 === 0x20 && $b1 === 0x02) {
            return false;
        }

        return true;
    }

    private static function normalizeCurrency(string $currency): string
    {
        $clean = strtoupper(trim($currency));
        if (preg_match('/\A[A-Z0-9]{2,10}\z/', $clean) !== 1) {
            throw new InvalidArgumentException("Invalid Paymos currency code: {$currency}");
        }

        return $clean;
    }

    private static function validateResourceId(string $id, string $name): string
    {
        $clean = trim($id);
        if (preg_match('/\A[a-zA-Z0-9_-]{4,128}\z/', $clean) !== 1) {
            throw new InvalidArgumentException("Invalid Paymos {$name} format.");
        }

        return $clean;
    }

    /**
     * @param array<string, mixed>|null $payload
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, ?array $payload = null, string $query = ''): array
    {
        $body = '';
        if ($payload !== null) {
            try {
                $body = json_encode($payload, JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                throw new InvalidArgumentException('Paymos request payload could not be encoded as valid UTF-8 JSON.', 0, $e);
            }
        }

        $timestamp = (string) $this->now();
        $headers = [
            'Accept' => 'application/json',
            'Authorization' => self::authorizationHeader(
                $this->apiKey,
                $this->apiSecret,
                $timestamp,
                $method,
                $path,
                $query,
                $body
            ),
            'User-Agent' => self::USER_AGENT,
            'X-Request-Timestamp' => $timestamp,
        ];
        if ($body !== '') {
            $headers['Content-Type'] = 'application/json';
        }

        $url = $this->baseUrl . $path . $query;
        if ($this->transport !== null) {
            /** @var array{status:int, body:string} $res */
            $res = ($this->transport)($method, $url, $headers, $body);
            $status = (int) ($res['status'] ?? 0);
            $rawBody = (string) ($res['body'] ?? '');
        } elseif (function_exists('curl_init')) {
            [$status, $rawBody] = $this->curlRequest($method, $url, $headers, $body);
        } else {
            [$status, $rawBody] = $this->streamRequest($method, $url, $headers, $body);
        }

        $this->lastStatusCode = $status;

        if ($status < 200 || $status >= 300) {
            $decodedErr = $rawBody !== '' ? json_decode($rawBody, true) : null;
            $detail = is_array($decodedErr)
                ? (string) ($decodedErr['detail'] ?? $decodedErr['message'] ?? $decodedErr['title'] ?? 'API request failed')
                : 'API request failed';
            throw new RuntimeException("Paymos API HTTP {$status}: {$detail}", $status);
        }

        /** @var array<string, mixed> $decoded */
        $decoded = self::decodeJsonObject($rawBody, 'Paymos API returned unexpected non-object JSON.');

        return $decoded;
    }

    /**
     * HTTPS-only ext-curl transport with strict TLS verification and redirects disabled.
     *
     * @param array<string, string> $headers
     * @return array{0:int, 1:string}
     */
    private function curlRequest(string $method, string $url, array $headers, string $body): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Failed to initialize cURL for Paymos request.');
        }

        $headerLines = [];
        foreach ($headers as $key => $value) {
            $headerLines[] = "{$key}: {$value}";
        }

        $opts = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => min(10, $this->timeoutSeconds),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];

        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $opts[CURLOPT_PROTOCOLS_STR] = 'https';
        } elseif (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTPS')) {
            $opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
        }
        if (defined('CURLOPT_REDIR_PROTOCOLS_STR')) {
            $opts[CURLOPT_REDIR_PROTOCOLS_STR] = 'https';
        } elseif (defined('CURLOPT_REDIR_PROTOCOLS') && defined('CURLPROTO_HTTPS')) {
            $opts[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTPS;
        }

        if ($body !== '') {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }

        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $err = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($raw === false) {
            throw new RuntimeException("Paymos HTTPS request failed: {$err}");
        }

        return [$status, (string) $raw];
    }

    /**
     * Stream transport fallback when ext-curl is unavailable.
     *
     * Uses http_get_last_response_headers() on PHP 8.4+ with backward-compatible fallback.
     *
     * @param array<string, string> $headers
     * @return array{0:int, 1:string}
     */
    private function streamRequest(string $method, string $url, array $headers, string $body): array
    {
        $headerLines = [];
        foreach ($headers as $key => $value) {
            $headerLines[] = "{$key}: {$value}";
        }

        $httpOptions = [
            'method' => $method,
            'header' => implode("\r\n", $headerLines),
            'ignore_errors' => true,
            'follow_location' => 0,
            'max_redirects' => 0,
            'timeout' => $this->timeoutSeconds,
        ];
        if ($body !== '') {
            $httpOptions['content'] = $body;
        }

        $context = stream_context_create([
            'http' => $httpOptions,
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);

        $http_response_header = [];
        $raw = @file_get_contents($url, false, $context);
        $responseHeaders = function_exists('http_get_last_response_headers')
            ? (http_get_last_response_headers() ?? [])
            : $http_response_header;

        if ($raw === false) {
            $lastError = error_get_last();
            $message = is_array($lastError) ? (string) ($lastError['message'] ?? 'connection failed') : 'connection failed';
            throw new RuntimeException("Paymos HTTPS request failed: {$message}");
        }

        $status = 0;
        foreach ($responseHeaders as $line) {
            if (preg_match('/\AHTTP\/\S+\s+(\d{3})\b/', $line, $matches) === 1) {
                $status = (int) $matches[1];
            }
        }

        return [$status, $raw];
    }
}
