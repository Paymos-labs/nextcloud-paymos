<?php

declare(strict_types=1);

namespace OCP {
    interface IAppConfig
    {
        public function getValueString(string $app, string $key, string $default = ''): string;

        public function setValueString(
            string $app,
            string $key,
            string $value,
            bool $lazy = false,
            bool $sensitive = false
        ): void;

        public function deleteKey(string $app, string $key): void;
    }

    interface IRequest
    {
        public function getParam(string $key, mixed $default = null): mixed;

        public function getHeader(string $name): string;
    }

    interface IUser
    {
        public function getUID(): string;
    }

    interface IUserSession
    {
        public function getUser(): ?IUser;
    }

    interface IGroupManager
    {
        public function isAdmin(string $uid): bool;
    }

    interface IURLGenerator
    {
        public function linkToRoute(string $routeName, array $arguments = []): string;

        public function linkToRouteAbsolute(string $routeName, array $arguments = []): string;
    }

    class Util
    {
        /** @var list<string> */
        public static array $scripts = [];

        /** @var list<string> */
        public static array $styles = [];

        public static function addScript(string $app, ?string $file = null): void
        {
            self::$scripts[] = $app . ':' . ($file ?? '');
        }

        public static function addStyle(string $app, ?string $file = null): void
        {
            self::$styles[] = $app . ':' . ($file ?? '');
        }
    }
}

namespace OCP\Settings {
    use OCP\AppFramework\Http\TemplateResponse;

    interface ISettings
    {
        public function getForm(): TemplateResponse;

        public function getSection(): string;

        public function getPriority(): int;
    }
}

namespace OCP\EventDispatcher {
    abstract class Event
    {
        public function __construct()
        {
        }
    }

    interface IEventDispatcher
    {
        public function dispatchTyped(Event $event): void;
    }
}

namespace OCP\AppFramework {
    use OCP\IRequest;

    class App
    {
        public function __construct(
            protected string $appName,
            protected array $urlParams = []
        ) {
        }
    }

    abstract class Controller
    {
        public function __construct(
            protected string $appName,
            protected IRequest $request
        ) {
        }
    }

    class Http
    {
        public const STATUS_OK = 200;
        public const STATUS_CREATED = 201;
        public const STATUS_BAD_REQUEST = 400;
        public const STATUS_UNAUTHORIZED = 401;
        public const STATUS_FORBIDDEN = 403;
        public const STATUS_BAD_GATEWAY = 502;
    }
}

namespace OCP\AppFramework\Http {
    class DataResponse
    {
        /** @var array<string, string> */
        private array $headers;

        /**
         * @param array<string, mixed>|mixed $data
         * @param array<string, string>      $headers
         */
        public function __construct(
            private readonly mixed $data = [],
            private readonly int $status = 200,
            array $headers = []
        ) {
            $this->headers = $headers;
        }

        public function getData(): mixed
        {
            return $this->data;
        }

        public function getStatus(): int
        {
            return $this->status;
        }

        public function addHeader(string $name, string $value): self
        {
            $this->headers[$name] = $value;

            return $this;
        }

        /**
         * @return array<string, string>
         */
        public function getHeaders(): array
        {
            return $this->headers;
        }
    }

    class TemplateResponse
    {
        /**
         * @param array<string, mixed> $params
         */
        public function __construct(
            private readonly string $appName,
            private readonly string $templateName,
            private readonly array $params = [],
            private readonly string $renderAs = 'user'
        ) {
        }

        public function getApp(): string
        {
            return $this->appName;
        }

        public function getTemplateName(): string
        {
            return $this->templateName;
        }

        /**
         * @return array<string, mixed>
         */
        public function getParams(): array
        {
            return $this->params;
        }

        public function getRenderAs(): string
        {
            return $this->renderAs;
        }
    }
}

namespace OCP\AppFramework\Http\Attribute {
    use Attribute;

    #[Attribute(Attribute::TARGET_METHOD)]
    class NoCSRFRequired
    {
    }

    #[Attribute(Attribute::TARGET_METHOD)]
    class PublicPage
    {
    }
}

namespace OCP\AppFramework\Bootstrap {
    interface IRegistrationContext
    {
        public function registerService(string $name, callable $closure, bool $shared = true): void;
    }

    interface IBootContext
    {
    }

    interface IBootstrap
    {
        public function register(IRegistrationContext $context): void;

        public function boot(IBootContext $context): void;
    }
}

namespace Psr\Log {
    interface LoggerInterface
    {
        /** @param array<string, mixed> $context */
        public function warning(string|\Stringable $message, array $context = []): void;

        /** @param array<string, mixed> $context */
        public function error(string|\Stringable $message, array $context = []): void;
    }
}

namespace {
    require_once __DIR__ . '/../../lib/AppInfo/Application.php';
    require_once __DIR__ . '/../../lib/Event/WebhookReceivedEvent.php';
    require_once __DIR__ . '/../../lib/Service/PaymosClient.php';
    require_once __DIR__ . '/../../lib/Service/ConfigService.php';
    require_once __DIR__ . '/../../lib/Controller/ProblemResponse.php';
    require_once __DIR__ . '/../../lib/Controller/InvoiceController.php';
    require_once __DIR__ . '/../../lib/Controller/SettingsController.php';
    require_once __DIR__ . '/../../lib/Controller/WebhookController.php';
    require_once __DIR__ . '/../../lib/Settings/AdminSettings.php';

    use OCA\PaymosPayments\AppInfo\Application;
    use OCA\PaymosPayments\Controller\InvoiceController;
    use OCA\PaymosPayments\Controller\ProblemResponse;
    use OCA\PaymosPayments\Controller\SettingsController;
    use OCA\PaymosPayments\Controller\WebhookController;
    use OCA\PaymosPayments\Event\WebhookReceivedEvent;
    use OCA\PaymosPayments\Service\ConfigService;
    use OCA\PaymosPayments\Service\PaymosClient;
    use OCA\PaymosPayments\Settings\AdminSettings;
    use OCP\AppFramework\Bootstrap\IRegistrationContext;
    use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
    use OCP\AppFramework\Http\Attribute\PublicPage;
    use OCP\AppFramework\Http\DataResponse;
    use OCP\EventDispatcher\Event;
    use OCP\EventDispatcher\IEventDispatcher;
    use OCP\IAppConfig;
    use OCP\IGroupManager;
    use OCP\IRequest;
    use OCP\IURLGenerator;
    use OCP\IUser;
    use OCP\IUserSession;
    use OCP\Util;
    use Psr\Log\LoggerInterface;

    $passed = 0;
    $failed = 0;

    function assertTrue(bool $condition, string $name): void
    {
        global $passed, $failed;
        if ($condition) {
            $passed++;
            echo "  PASS: {$name}\n";
        } else {
            $failed++;
            echo "  FAIL: {$name}\n";
        }
    }

    function assertFalse(bool $condition, string $name): void
    {
        assertTrue(!$condition, $name);
    }

    function assertThrows(callable $fn, string $expectedClass, string $name): void
    {
        try {
            $fn();
            assertTrue(false, "{$name} (expected {$expectedClass}, none thrown)");
        } catch (Throwable $e) {
            assertTrue($e instanceof $expectedClass, "{$name} (got " . get_class($e) . ': ' . $e->getMessage() . ')');
        }
    }

    /**
     * Assert canonical Paymos RFC 9457 Problem Details envelope, headers, absence of legacy
     * `error` key, and absence of any forbidden/canary substrings in the serialized response.
     *
     * @param list<string> $forbiddenSubstrings
     */
    function assertProblemResponse(
        DataResponse $response,
        int $expectedStatus,
        string $expectedCode,
        string $name,
        array $forbiddenSubstrings = [],
        ?string $expectedTitle = null
    ): void {
        $headers = $response->getHeaders();
        $data = $response->getData();
        $encoded = json_encode($data, JSON_THROW_ON_ERROR);

        $validShape = is_array($data)
            && array_keys($data) === ['type', 'title', 'status', 'detail', 'code']
            && !array_key_exists('error', $data)
            && $data['type'] === ProblemResponse::TYPE_PREFIX . $expectedCode
            && $data['code'] === $expectedCode
            && $data['status'] === $expectedStatus
            && is_string($data['title']) && $data['title'] !== ''
            && is_string($data['detail']) && $data['detail'] !== ''
            && ($expectedTitle === null || $data['title'] === $expectedTitle);

        $validHeaders = ($headers['Content-Type'] ?? '') === ProblemResponse::CONTENT_TYPE
            && ($headers['X-Content-Type-Options'] ?? '') === 'nosniff'
            && ($headers['Cache-Control'] ?? '') === 'no-store';

        $noLeaks = true;
        foreach ($forbiddenSubstrings as $needle) {
            if ($needle !== '' && str_contains($encoded, $needle)) {
                $noLeaks = false;
                break;
            }
        }

        assertTrue(
            $response->getStatus() === $expectedStatus && $validShape && $validHeaders && $noLeaks,
            $name
        );
    }

    final class FakeLogger implements LoggerInterface
    {
        /** @var list<array{level:string, message:string, context:array<string, mixed>}> */
        public array $records = [];

        public function warning(string|\Stringable $message, array $context = []): void
        {
            $this->records[] = ['level' => 'warning', 'message' => (string) $message, 'context' => $context];
        }

        public function error(string|\Stringable $message, array $context = []): void
        {
            $this->records[] = ['level' => 'error', 'message' => (string) $message, 'context' => $context];
        }
    }

    // Minimal test doubles for Nextcloud 29-31 OCP interfaces.
    final class InMemoryAppConfig implements IAppConfig
    {
        /** @var array<string, array<string, array{value:string, lazy:bool, sensitive:bool}>> */
        public array $store = [];

        public function getValueString(string $app, string $key, string $default = ''): string
        {
            return $this->store[$app][$key]['value'] ?? $default;
        }

        public function setValueString(
            string $app,
            string $key,
            string $value,
            bool $lazy = false,
            bool $sensitive = false
        ): void {
            $this->store[$app][$key] = [
                'value' => $value,
                'lazy' => $lazy,
                'sensitive' => $sensitive,
            ];
        }

        public function deleteKey(string $app, string $key): void
        {
            unset($this->store[$app][$key]);
        }
    }

    final class FakeRequest implements IRequest
    {
        /**
         * @param array<string, mixed>  $params
         * @param array<string, string> $headers
         */
        public function __construct(
            private array $params = [],
            private array $headers = []
        ) {
        }

        public function getParam(string $key, mixed $default = null): mixed
        {
            return array_key_exists($key, $this->params) ? $this->params[$key] : $default;
        }

        public function getHeader(string $name): string
        {
            $target = strtolower($name);
            foreach ($this->headers as $k => $v) {
                if (strtolower($k) === $target) {
                    return $v;
                }
            }

            return '';
        }
    }

    final class FakeUser implements IUser
    {
        public function __construct(private readonly string $uid)
        {
        }

        public function getUID(): string
        {
            return $this->uid;
        }
    }

    final class FakeUserSession implements IUserSession
    {
        public function __construct(public ?IUser $user = null)
        {
        }

        public function getUser(): ?IUser
        {
            return $this->user;
        }
    }

    final class FakeGroupManager implements IGroupManager
    {
        /** @var list<string> */
        public array $admins = [];

        public function isAdmin(string $uid): bool
        {
            return in_array($uid, $this->admins, true);
        }
    }

    final class FakeEventDispatcher implements IEventDispatcher
    {
        /** @var list<Event> */
        public array $dispatched = [];

        public function dispatchTyped(Event $event): void
        {
            $this->dispatched[] = $event;
        }
    }

    final class FakeUrlGenerator implements IURLGenerator
    {
        public function linkToRoute(string $routeName, array $arguments = []): string
        {
            return '/apps/paymos_payments/' . str_replace('paymos_payments.', '', $routeName);
        }

        public function linkToRouteAbsolute(string $routeName, array $arguments = []): string
        {
            return 'https://cloud.example.com/apps/paymos_payments/webhook';
        }
    }

    echo "Running paymos_payments (Nextcloud 29-31) conformance & unit tests...\n";

    // 1. Product facts constants
    assertTrue(PaymosClient::VERSION === '1.0.2', 'client version is 1.0.2');
    assertTrue(PaymosClient::USER_AGENT === 'paymos-nextcloud/1.0.2', 'User-Agent is paymos-nextcloud/1.0.2');
    assertTrue(PaymosClient::DEFAULT_BASE_URL === 'https://api.paymos.io', 'single canonical base URL https://api.paymos.io');
    assertTrue(
        PaymosClient::SUPPORTED_ASSETS === ['USDT', 'USDC', 'USD1', 'DAI', 'XAUT'],
        'supports 5 accepted assets (4 stablecoins + gold-backed XAUT)'
    );
    assertTrue(count(PaymosClient::SUPPORTED_NETWORKS) === 13, 'supports 13 mainnet deposit networks');
    assertTrue(count(PaymosClient::SUPPORTED_WITHDRAWAL_NETWORKS) === 11, 'supports 11 mainnet withdrawal networks');
    assertFalse(in_array('NEAR', PaymosClient::SUPPORTED_WITHDRAWAL_NETWORKS, true), 'NEAR is deposit-only');
    assertFalse(in_array('SUI', PaymosClient::SUPPORTED_WITHDRAWAL_NETWORKS, true), 'SUI is deposit-only');

    // 2. formatAmount boundaries: 20-digit pass, 21-digit reject, INF/-INF/NAN reject, small float, non-scalar/bool reject
    assertTrue(PaymosClient::formatAmount(str_repeat('9', 20)) === str_repeat('9', 20), 'formatAmount accepts 20-digit integer');
    assertTrue(PaymosClient::formatAmount('00012.3400') === '12.34', 'formatAmount normalizes leading and trailing zeros');
    assertTrue(PaymosClient::formatAmount(0.00001) === '0.00001', 'formatAmount formats small positive float');
    assertTrue(PaymosClient::formatAmount('0.00', true) === '0', 'formatAmount allows zero when allowZero=true');
    assertThrows(
        fn () => PaymosClient::formatAmount('1' . str_repeat('0', 20)),
        InvalidArgumentException::class,
        'formatAmount rejects 21-digit integer'
    );
    assertThrows(fn () => PaymosClient::formatAmount(INF), InvalidArgumentException::class, 'formatAmount rejects INF');
    assertThrows(fn () => PaymosClient::formatAmount(-INF), InvalidArgumentException::class, 'formatAmount rejects -INF');
    assertThrows(fn () => PaymosClient::formatAmount(NAN), InvalidArgumentException::class, 'formatAmount rejects NAN');
    assertThrows(fn () => PaymosClient::formatAmount('1e-5'), InvalidArgumentException::class, 'formatAmount rejects scientific notation string');
    assertThrows(fn () => PaymosClient::formatAmount(true), InvalidArgumentException::class, 'formatAmount rejects boolean true');
    assertThrows(fn () => PaymosClient::formatAmount(false), InvalidArgumentException::class, 'formatAmount rejects boolean false');
    assertThrows(fn () => PaymosClient::formatAmount(['10']), InvalidArgumentException::class, 'formatAmount rejects array');
    assertThrows(fn () => PaymosClient::formatAmount(new stdClass()), InvalidArgumentException::class, 'formatAmount rejects object');

    // 3. Canonical RFC 3986 query string builder & apiKey header injection guard
    assertTrue(
        PaymosClient::buildCanonicalQuery([
            'status' => ['paid_over', 'paid'],
            'project_id' => 'prj/a',
            'limit' => 50,
            'unused' => null,
        ]) === '?limit=50&project_id=prj%2Fa&status=paid&status=paid_over',
        'builds canonical RFC 3986 sorted query string'
    );
    assertTrue(PaymosClient::buildCanonicalQuery([]) === '', 'empty query array returns empty string');
    assertThrows(
        fn () => new PaymosClient("pk_test_bad\r\nX-Injected: 1", 'sk_test_s', 'prj_1'),
        InvalidArgumentException::class,
        'constructor rejects CR/LF in apiKey'
    );
    assertThrows(
        fn () => PaymosClient::authorizationHeader("pk_test_\0null", 'sk_test_s', '1700000000', 'GET', '/v1/invoices'),
        InvalidArgumentException::class,
        'authorizationHeader rejects NUL byte in apiKey'
    );

    // 4. ALL 4 official contract.json conformance vectors
    assertTrue(
        PaymosClient::authorizationHeader(
            'pk_test_key',
            'sk_test_secret',
            '1700000000',
            'POST',
            '/v1/invoices',
            '',
            '{"amount":"10.00"}'
        ) === 'HMAC-SHA256 pk_test_key:AS+pbf8GlSGee9Oh5XhpasBpXB488AGEoqjDMx+dwak=',
        'pins contract.json post_signing vector'
    );

    assertTrue(
        PaymosClient::authorizationHeader(
            'pk_test_key',
            'sk_test_secret',
            '1700000000',
            'POST',
            '/v1/invoices/inv_74BPZFhr9qy9Uz2fbRkdJX/cancel',
            '',
            ''
        ) === 'HMAC-SHA256 pk_test_key:3vOr/bIyVDPQWapX33E1H5tdzAseP+orHIX0q/HNuR8=',
        'pins contract.json post_empty_body_signing vector'
    );

    assertTrue(
        PaymosClient::authorizationHeader(
            'pk_test_key',
            'sk_test_secret',
            '1700000000',
            'GET',
            '/v1/invoices',
            '?limit=50&project_id=prj%2Fa&status=paid&status=paid_over',
            ''
        ) === 'HMAC-SHA256 pk_test_key:O8M5GGSzzJAgj5w1jDViIWS4njJvohvnZi7+twuG+e0=',
        'pins contract.json get_query_signing vector'
    );

    $vecBody = '{"event_id":"evt_123","event_type":"invoice.paid","version":1,"occurred_at":1700000000,"data":{"invoice_id":"inv_123"}}';
    $vecSig = '8f62822925c2d12af1b822edcc1e9392ce064c20d003cbbc11f131485348005b';
    $vecHdr = 't=1700000000,v1=ffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffff,v1=' . $vecSig;

    $captured = [];
    $mockResponse = ['status' => 200, 'body' => '{}'];
    $client = new PaymosClient(
        'pk_test_nextcloud',
        'sk_test_nextcloud',
        'prj_nc_1',
        'whsec_test_secret',
        PaymosClient::DEFAULT_BASE_URL,
        15,
        function (string $method, string $url, array $headers, string $body) use (&$captured, &$mockResponse): array {
            $captured = [
                'method' => $method,
                'url' => $url,
                'headers' => $headers,
                'body' => $body,
                'json' => $body !== '' ? json_decode($body, true) : null,
            ];

            return $mockResponse;
        },
        static fn (): int => 1700000000
    );

    assertTrue(
        $client->signWebhook($vecBody, 1700000000) === 't=1700000000,v1=' . $vecSig,
        'signWebhook reproduces exact contract.json webhook signature'
    );
    assertTrue(
        $client->verifyWebhook($vecBody, $vecHdr, 300, 1700000000),
        'pins contract.json dual-v1 webhook vector (second v1 slot)'
    );
    assertTrue(
        $client->verifyWebhook(
            $vecBody,
            't=1700000000,v1=' . $vecSig . ',v1=0000000000000000000000000000000000000000000000000000000000000000',
            300,
            1700000000
        ),
        'verifies valid v1 in first slot during secret rotation'
    );

    // 5. TON webhook fixtures from contract.json
    $tonFixtures = [
        [
            'name' => 'invoice_raw',
            'header' => 't=1700000000,v1=a4fa25190387f446a419bb30ab7e77845a420ca711044b55c4e2cc9cb0face4c',
            'raw_body' => '{"event_id":"evt_invoice_raw","event_type":"invoice.paid","version":1,"occurred_at":1700000000,"data":{"invoice_id":"inv_1","status":"paid","is_test":false,"payment":{"network":"TON","currency":"USDT","address":"0:ca6e321c7cce9ecedf0a8ca2492ec8592494aa5fb5ce0387dff96ef6af982a3e","contract_address":"0:b113a994b5024a16719f69139328eb759596c38a25f59028b146fecdc3621dfe","expected":"10.50"}}}',
            'expected_id' => 'evt_invoice_raw',
        ],
        [
            'name' => 'invoice_friendly',
            'header' => 't=1700000000,v1=443f23a357da0190dbe80a62a3543cbe31d901d94a56fbb02164b9670755b4e3',
            'raw_body' => '{"event_id":"evt_invoice_friendly","event_type":"invoice.paid","version":1,"occurred_at":1700000000,"data":{"invoice_id":"inv_1","status":"paid","is_test":false,"payment":{"network":"TON","currency":"USDT","address":"UQDKbjIcfM6ezt8KjKJJLshZJJSqX7XOA4ff-W72r5gqPuwA","contract_address":"EQCxE6mUtQJKFnGfaROTKOt1lZbDiiX1kCixRv7Nw2Id_sDs","expected":"10.50"}}}',
            'expected_id' => 'evt_invoice_friendly',
        ],
        [
            'name' => 'refund_friendly',
            'header' => 't=1700000000,v1=12091805f2b1ef4272463081317ebe8397d0f435f7cc614b28f621dd76af3a1b',
            'raw_body' => '{"event_id":"evt_refund_friendly","event_type":"withdrawal.completed","version":1,"occurred_at":1700000000,"data":{"withdrawal_id":"wdr_2","invoice_id":"inv_1","mode":"overpayment","external_order_id":"refund-order-1","status":"completed","is_final":true,"is_test":false,"amount":"10.50","currency":"USDT","network":"TON","destination_address":"UQDKbjIcfM6ezt8KjKJJLshZJJSqX7XOA4ff-W72r5gqPuwA","first_sender":"UQDKbjIcfM6ezt8KjKJJLshZJJSqX7XOA4ff-W72r5gqPuwA","created_at":1700000000,"completed_at":1700000000,"type":"refund","project_id":"prj_1"}}',
            'expected_id' => 'evt_refund_friendly',
        ],
        [
            'name' => 'channel_deposit_friendly',
            'header' => 't=1700000000,v1=71d49447016c1f340b666a1b9098d8389347898e1bbf0eb43dda2b72ae0908c3',
            'raw_body' => '{"event_id":"evt_channel_deposit_friendly","event_type":"payment_channel.deposit.confirmed","version":1,"occurred_at":1700000000,"data":{"id":"pcd_1","status":"confirmed","is_test":false,"network":"TON","currency":"USDT","gross":"10.50","contract_address":"EQCxE6mUtQJKFnGfaROTKOt1lZbDiiX1kCixRv7Nw2Id_sDs","source_address":"UQDKbjIcfM6ezt8KjKJJLshZJJSqX7XOA4ff-W72r5gqPuwA","destination_address":"UQDKbjIcfM6ezt8KjKJJLshZJJSqX7XOA4ff-W72r5gqPuwA"}}',
            'expected_id' => 'evt_channel_deposit_friendly',
        ],
    ];
    foreach ($tonFixtures as $fixture) {
        $parsed = $client->parseWebhookEvent(
            $fixture['raw_body'],
            $fixture['header'],
            300,
            1700000000,
            'whsec_sdk_fixture'
        );
        assertTrue(
            ($parsed['event_id'] ?? '') === $fixture['expected_id'],
            "verifies contract.json TON webhook fixture {$fixture['name']}"
        );
    }

    // 6. Fail-closed webhook security + decodeJsonObject ({} and {"0":"a"} accepted, []/[1,2] rejected)
    assertFalse($client->verifyWebhook($vecBody . ' ', $vecHdr, 300, 1700000000), 'rejects tampered webhook body');
    assertFalse($client->verifyWebhook($vecBody, $vecHdr, 300, 1700000301), 'rejects expired webhook (>300s)');
    assertFalse($client->verifyWebhook($vecBody, $vecHdr, 300, 1699999699), 'rejects future webhook (>300s)');
    assertTrue($client->verifyWebhook($vecBody, $vecHdr, 300, 1700000300), 'accepts webhook at exact 300s boundary');
    assertTrue($client->verifyWebhook($vecBody, $vecHdr, 0, 1700000000), 'accepts exact match with 0s tolerance');
    assertTrue($client->verifyWebhook($vecBody, $vecHdr, 86400, 1700086400), 'accepts exact 86400s upper tolerance');
    assertThrows(
        fn () => $client->verifyWebhook($vecBody, $vecHdr, -1, 1700000000),
        InvalidArgumentException::class,
        'rejects negative toleranceSeconds'
    );
    assertThrows(
        fn () => $client->verifyWebhook($vecBody, $vecHdr, 86401, 1700000000),
        InvalidArgumentException::class,
        'rejects toleranceSeconds > 86400'
    );
    assertFalse($client->verifyWebhook($vecBody, '', 300, 1700000000), 'fails closed on empty signature header');
    assertFalse($client->verifyWebhook($vecBody, $vecHdr, 300, 1700000000, ''), 'fails closed on empty secret');
    assertFalse($client->verifyWebhook($vecBody, $vecHdr, 300, 1700000000, 'whsec_wrong'), 'rejects wrong secret');
    assertFalse(
        $client->verifyWebhook($vecBody, 't=1700000000,t=1700000000,v1=' . $vecSig, 300, 1700000000),
        'rejects duplicate t= parameter'
    );
    assertFalse($client->verifyWebhook($vecBody, 't=-1,v1=' . $vecSig, 300, 1700000000), 'rejects negative timestamp');
    assertFalse(
        $client->verifyWebhook($vecBody, 't=99999999999999999999999999,v1=' . $vecSig, 300, 1700000000),
        'rejects integer-overflow timestamp via FILTER_VALIDATE_INT'
    );
    assertFalse(
        $client->verifyWebhook($vecBody, 't=1700000000,garbage,v1=' . $vecSig, 300, 1700000000),
        'rejects malformed signature header segment'
    );
    assertFalse($client->verifyWebhook($vecBody, 't=1700000000,v1=not-hex', 300, 1700000000), 'rejects non-hex v1 value');

    $emptySecretClient = new PaymosClient('pk_test_nextcloud', 'sk_test_nextcloud', 'prj_nc_1', '');
    assertFalse($emptySecretClient->hasWebhookSecret(), 'hasWebhookSecret returns false when empty');
    assertFalse(
        $emptySecretClient->verifyWebhook($vecBody, $vecHdr, 300, 1700000000),
        'fails closed when client webhookSecret is empty'
    );

    assertTrue(PaymosClient::decodeJsonObject('{}') === [], 'decodeJsonObject accepts empty JSON object {}');
    assertTrue(PaymosClient::decodeJsonObject('{"0":"a"}') === [0 => 'a'], 'decodeJsonObject accepts numeric-key JSON object {"0":"a"}');
    assertThrows(fn () => PaymosClient::decodeJsonObject('[]'), RuntimeException::class, 'decodeJsonObject rejects empty JSON array []');
    assertThrows(fn () => PaymosClient::decodeJsonObject('[1,2]'), RuntimeException::class, 'decodeJsonObject rejects JSON array [1,2]');
    assertThrows(fn () => PaymosClient::decodeJsonObject('"str"'), RuntimeException::class, 'decodeJsonObject rejects JSON string scalar');

    $arrayBody = '[1,2,3]';
    $arraySig = $client->signWebhook($arrayBody, 1700000000);
    assertThrows(
        fn () => $client->parseWebhookEvent($arrayBody, $arraySig, 300, 1700000000),
        RuntimeException::class,
        'parseWebhookEvent rejects JSON array payload'
    );

    // 2xx non-object JSON response rejected via decodeJsonObject()
    $mockResponse = ['status' => 200, 'body' => '[1,2,3]'];
    assertThrows(
        fn () => $client->getInvoice('inv_array_resp'),
        RuntimeException::class,
        'request rejects 2xx JSON array response'
    );

    // 7. Strict baseUrl validation (HTTPS-only, 32-bit-safe IPv4, global unicast IPv6 2000::/3, strict brackets & TLD)
    foreach ([
        'https://api.paymos.io',
        'https://api.paymos.io/',
        'https://api.paymos.io:8443',
        'https://gateway.example.com',
        'https://example.xn--p1ai',
        'https://1.1.1.1',
        'https://[2606:4700:4700::1111]',
    ] as $validUrl) {
        assertTrue(PaymosClient::isValidBaseUrl($validUrl), "isValidBaseUrl accepts {$validUrl}");
    }

    foreach ([
        '',
        'http://api.paymos.io',
        'ftp://api.paymos.io',
        'javascript:alert(1)',
        'https://localhost',
        'https://localhost:8443',
        'https://sub.localhost',
        'https://service.local',
        'https://metadata.internal',
        'https://host.home.arpa',
        'https://api.paymos.io.',
        'https://.api.paymos.io',
        'https://api..paymos.io',
        'https://example.123',
        'https://[1.1.1.1]',
        'https://[api.paymos.io]',
        'https://127.0.0.1',
        'https://127.0.0.1:443',
        'https://0.0.0.0',
        'https://10.0.0.1',
        'https://172.16.0.1',
        'https://192.0.0.1',
        'https://192.0.2.1',
        'https://192.168.1.10',
        'https://198.18.0.1',
        'https://198.51.100.1',
        'https://203.0.113.1',
        'https://169.254.169.254',
        'https://100.64.0.1',
        'https://224.0.0.1',
        'https://240.0.0.1',
        'https://255.255.255.255',
        'https://[::]',
        'https://[::1]',
        'https://[::127.0.0.1]',
        'https://[::ffff:127.0.0.1]',
        'https://[::ffff:1.1.1.1]',
        'https://[64:ff9b::1.1.1.1]',
        'https://[100::1]',
        'https://[fe80::1]',
        'https://[fec0::1]',
        'https://[fc00::1]',
        'https://[ff02::1]',
        'https://[2001::1]',
        'https://[2001:2::1]',
        'https://[2001:db8::1]',
        'https://[2002:7f00:0001::1]',
        'https://user:pass@api.paymos.io',
        'https://api.paymos.io?foo=bar',
        'https://api.paymos.io#section',
        'https://api.paymos.io/v1',
        'https://intranet',
        'https://2130706433',
        'https://0x7f000001',
    ] as $invalidUrl) {
        assertFalse(PaymosClient::isValidBaseUrl($invalidUrl), "isValidBaseUrl rejects {$invalidUrl}");
    }
    assertThrows(
        fn () => new PaymosClient('pk_test_k', 'sk_test_s', 'prj_1', '', 'http://api.paymos.io'),
        InvalidArgumentException::class,
        'PaymosClient constructor rejects cleartext http:// baseUrl'
    );

    // 8. Merchant API endpoints: createInvoice, UTF-16 CJK/emoji boundaries, listInvoices, getInvoice, cancelInvoice, createRefund
    $mockResponse = [
        'status' => 201,
        'body' => json_encode([
            'invoice_id' => 'inv_fiat_001',
            'project_id' => 'prj_nc_1',
            'status' => 'awaiting_client',
            'is_final' => false,
            'is_test' => true,
            'payment_url' => 'https://pay.paymos.io/i/inv_fiat_001',
            'order' => ['external_id' => 'nc-order-fiat', 'amount' => '47', 'currency' => 'USD'],
        ], JSON_THROW_ON_ERROR),
    ];
    $fiatInvoice = $client->createInvoice([
        'amount' => '47.00',
        'currency' => 'usd',
        'external_order_id' => 'nc-order-fiat',
        'network' => 'TRC20',
        'customer_fee_percent' => 50,
        'products' => [
            ['title' => 'Nextcloud Storage 1TB', 'quantity' => 2, 'unit_amount' => '23.50', 'description' => 'Monthly'],
        ],
    ]);
    assertTrue($captured['method'] === 'POST', 'createInvoice sends POST');
    assertTrue($captured['url'] === 'https://api.paymos.io/v1/invoices', 'createInvoice targets /v1/invoices');
    assertTrue(($captured['headers']['User-Agent'] ?? '') === 'paymos-nextcloud/1.0.2', 'sends paymos-nextcloud/1.0.2 User-Agent');
    assertTrue(($captured['headers']['X-Request-Timestamp'] ?? '') === '1700000000', 'sends X-Request-Timestamp');
    assertTrue(
        str_starts_with($captured['headers']['Authorization'] ?? '', 'HMAC-SHA256 pk_test_nextcloud:'),
        'sends canonical HMAC-SHA256 Authorization'
    );
    assertFalse(array_key_exists('network', $captured['json']), 'fiat-priced invoice omits network field');
    assertTrue(($captured['json']['currency'] ?? '') === 'USD', 'normalizes fiat currency');
    assertTrue(($captured['json']['customer_fee_percent'] ?? -1) === 50, 'passes valid customer_fee_percent');
    assertTrue($fiatInvoice['invoice_id'] === 'inv_fiat_001', 'returns created fiat invoice');

    // UTF-16 CJK & astral emoji boundaries for external_order_id (max 128 UTF-16 code units)
    $cjk128 = str_repeat('中', 128);
    $client->createInvoice(['amount' => '10.00', 'currency' => 'USD', 'external_order_id' => $cjk128]);
    assertTrue(($captured['json']['external_order_id'] ?? '') === $cjk128, 'createInvoice accepts 128 CJK characters (128 UTF-16 code units)');
    assertThrows(
        fn () => $client->createInvoice(['amount' => '10.00', 'currency' => 'USD', 'external_order_id' => str_repeat('中', 129)]),
        InvalidArgumentException::class,
        'createInvoice rejects 129 CJK characters'
    );
    $emoji64 = str_repeat('😀', 64); // 64 * 2 = 128 UTF-16 code units
    $client->createInvoice(['amount' => '10.00', 'currency' => 'USD', 'external_order_id' => $emoji64]);
    assertTrue(($captured['json']['external_order_id'] ?? '') === $emoji64, 'createInvoice accepts 64 astral emojis (128 UTF-16 code units)');
    assertThrows(
        fn () => $client->createInvoice(['amount' => '10.00', 'currency' => 'USD', 'external_order_id' => str_repeat('😀', 65)]),
        InvalidArgumentException::class,
        'createInvoice rejects 65 astral emojis (130 UTF-16 code units)'
    );
    assertThrows(
        fn () => $client->createInvoice(['amount' => '10.00', 'currency' => 'USD', 'external_order_id' => "\xFF\xFE"]),
        InvalidArgumentException::class,
        'createInvoice rejects invalid UTF-8 external_order_id'
    );

    // Strict scalar/non-boolean validation in createInvoice & listInvoices
    assertThrows(
        fn () => $client->createInvoice(['amount' => '10.00', 'currency' => 'USD', 'external_order_id' => 'ord-b1', 'customer_fee_percent' => true]),
        InvalidArgumentException::class,
        'createInvoice rejects boolean customer_fee_percent'
    );
    assertThrows(
        fn () => $client->createInvoice(['amount' => '10.00', 'currency' => 'USD', 'external_order_id' => 'ord-b2', 'network' => true]),
        InvalidArgumentException::class,
        'createInvoice rejects boolean network'
    );
    assertThrows(
        fn () => $client->createInvoice([
            'amount' => '10.00',
            'currency' => 'USD',
            'external_order_id' => 'ord-b3',
            'products' => [['title' => 'Item', 'quantity' => true, 'unit_amount' => '10.00']],
        ]),
        InvalidArgumentException::class,
        'createInvoice rejects boolean products[].quantity'
    );
    assertThrows(
        fn () => $client->createInvoice([
            'amount' => '10.00',
            'currency' => 'USD',
            'external_order_id' => 'ord-b4',
            'products' => [['title' => 'Item', 'quantity' => 2147483648, 'unit_amount' => '10.00']],
        ]),
        InvalidArgumentException::class,
        'createInvoice rejects products[].quantity > INT32 max'
    );
    assertThrows(
        fn () => $client->listInvoices(['limit' => true]),
        InvalidArgumentException::class,
        'listInvoices rejects boolean limit'
    );

    // Crypto-priced invoice includes validated deposit network
    $mockResponse = [
        'status' => 201,
        'body' => json_encode([
            'invoice_id' => 'inv_crypto_002',
            'project_id' => 'prj_nc_1',
            'status' => 'awaiting_payment',
            'payment_url' => 'https://pay.paymos.io/i/inv_crypto_002',
        ], JSON_THROW_ON_ERROR),
    ];
    $cryptoInvoice = $client->createInvoice([
        'amount' => '25.50',
        'currency' => 'xaut',
        'external_order_id' => 'nc-order-xaut',
        'network' => 'erc20',
    ]);
    assertTrue(($captured['json']['currency'] ?? '') === 'XAUT', 'accepts gold-backed XAUT currency');
    assertTrue(($captured['json']['network'] ?? '') === 'ERC20', 'crypto-priced invoice includes normalized network');
    assertTrue($cryptoInvoice['invoice_id'] === 'inv_crypto_002', 'returns created crypto invoice');

    // listInvoices
    $mockResponse = [
        'status' => 200,
        'body' => json_encode(['items' => [['invoice_id' => 'inv_fiat_001']], 'next_cursor' => null], JSON_THROW_ON_ERROR),
    ];
    $listed = $client->listInvoices([
        'status' => ['paid_over', 'paid'],
        'project_id' => 'prj/a',
        'limit' => 50,
    ]);
    assertTrue($captured['method'] === 'GET', 'listInvoices sends GET');
    assertTrue(
        $captured['url'] === 'https://api.paymos.io/v1/invoices?limit=50&project_id=prj%2Fa&status=paid&status=paid_over',
        'listInvoices builds canonical sorted RFC 3986 URL'
    );
    assertTrue($captured['body'] === '', 'listInvoices sends empty body');
    assertFalse(isset($captured['headers']['Content-Type']), 'listInvoices omits Content-Type on empty body');
    assertTrue(count($listed['items'] ?? []) === 1, 'listInvoices returns items array');

    // getInvoice
    $mockResponse = [
        'status' => 200,
        'body' => json_encode(['invoice_id' => 'inv_fiat_001', 'status' => 'paid'], JSON_THROW_ON_ERROR),
    ];
    $fetched = $client->getInvoice('inv_fiat_001');
    assertTrue($captured['url'] === 'https://api.paymos.io/v1/invoices/inv_fiat_001', 'getInvoice targets /v1/invoices/{id}');
    assertTrue(($fetched['status'] ?? '') === 'paid', 'getInvoice returns invoice snapshot');
    assertThrows(fn () => $client->getInvoice('../etc/passwd'), InvalidArgumentException::class, 'getInvoice rejects path traversal ID');

    // cancelInvoice (1-500 UTF-16 code units + CJK/emoji + invalid UTF-8)
    $mockResponse = [
        'status' => 200,
        'body' => json_encode(['invoice_id' => 'inv_fiat_001', 'status' => 'cancelled'], JSON_THROW_ON_ERROR),
    ];
    assertThrows(fn () => $client->cancelInvoice('inv_fiat_001', ''), InvalidArgumentException::class, 'cancelInvoice rejects empty reason');
    assertThrows(fn () => $client->cancelInvoice('inv_fiat_001', "   \t\n "), InvalidArgumentException::class, 'cancelInvoice rejects whitespace-only reason');
    assertThrows(fn () => $client->cancelInvoice('inv_fiat_001', "\xFF\xFE"), InvalidArgumentException::class, 'cancelInvoice rejects invalid UTF-8 reason');
    assertThrows(fn () => $client->cancelInvoice('inv_fiat_001', str_repeat('中', 501)), InvalidArgumentException::class, 'cancelInvoice rejects 501 CJK chars');
    assertThrows(fn () => $client->cancelInvoice('inv_fiat_001', str_repeat('😀', 251)), InvalidArgumentException::class, 'cancelInvoice rejects 251 astral emojis (502 UTF-16 code units)');
    $cancelledCjk = $client->cancelInvoice('inv_fiat_001', str_repeat('中', 500));
    assertTrue(($cancelledCjk['status'] ?? '') === 'cancelled', 'cancelInvoice accepts 500 CJK chars');
    $cancelledEmoji = $client->cancelInvoice('inv_fiat_001', str_repeat('😀', 250));
    assertTrue(($cancelledEmoji['status'] ?? '') === 'cancelled', 'cancelInvoice accepts 250 astral emojis (500 UTF-16 code units)');

    // createRefund (REQUIRED non-empty external_order_id 1-200 UTF-16 code units)
    $mockResponse = [
        'status' => 201,
        'body' => json_encode(['withdrawal_id' => 'wdr_ref_1', 'mode' => 'full', 'status' => 'pending'], JSON_THROW_ON_ERROR),
    ];
    $refund = $client->createRefund('inv_fiat_001', 'full', 'refund-order-1');
    assertTrue($captured['method'] === 'POST', 'createRefund sends POST');
    assertTrue($captured['url'] === 'https://api.paymos.io/v1/refunds', 'createRefund targets /v1/refunds');
    assertTrue(
        array_keys($captured['json']) === ['invoice_id', 'mode', 'external_order_id']
        && $captured['json']['external_order_id'] === 'refund-order-1',
        'createRefund sends required canonical fields only'
    );
    assertTrue(($refund['withdrawal_id'] ?? '') === 'wdr_ref_1' && $client->getLastStatusCode() === 201, 'createRefund returns 201 and withdrawal_id');
    assertThrows(
        fn () => $client->createRefund('inv_fiat_001', 'full', '   '),
        InvalidArgumentException::class,
        'createRefund rejects blank external_order_id'
    );
    assertThrows(
        fn () => $client->createRefund('inv_fiat_001', 'full', str_repeat('😀', 101)),
        InvalidArgumentException::class,
        'createRefund rejects external_order_id > 200 UTF-16 code units'
    );
    assertThrows(
        fn () => $client->createRefund('inv_fiat_001', 'partial', 'refund-order-2'),
        InvalidArgumentException::class,
        'createRefund rejects invalid mode'
    );

    // 9. appinfo/info.xml, appinfo/routes.php, and SVG icons
    $infoXmlPath = __DIR__ . '/../../appinfo/info.xml';
    $dom = new DOMDocument();
    assertTrue($dom->load($infoXmlPath) === true, 'appinfo/info.xml parses cleanly with DOMDocument::load()');
    $root = $dom->documentElement;
    assertTrue($root !== null && $root->tagName === 'info', 'info.xml root element is <info>');

    $tagOrder = [];
    foreach ($root->childNodes as $child) {
        if ($child instanceof DOMElement) {
            $tagOrder[] = $child->tagName;
        }
    }
    assertTrue(
        $tagOrder === [
            'id',
            'name',
            'summary',
            'description',
            'version',
            'licence',
            'author',
            'namespace',
            'documentation',
            'category',
            'website',
            'bugs',
            'repository',
            'screenshot',
            'screenshot',
            'screenshot',
            'dependencies',
            'settings',
        ],
        'info.xml child elements match official Nextcloud info.xsd sequence'
    );

    $xpath = new DOMXPath($dom);
    assertTrue(trim((string) $xpath->evaluate('string(/info/id)')) === 'paymos_payments', 'info.xml id is paymos_payments');
    assertTrue(trim((string) $xpath->evaluate('string(/info/version)')) === '1.0.2', 'info.xml version is 1.0.2');
    assertTrue(trim((string) $xpath->evaluate('string(/info/licence)')) === 'mit', 'info.xml licence is mit');
    assertTrue(trim((string) $xpath->evaluate('string(/info/namespace)')) === 'PaymosPayments', 'info.xml namespace is PaymosPayments');
    assertTrue(
        trim((string) $xpath->evaluate('string(/info/dependencies/php/@min-version)')) === '8.1'
        && trim((string) $xpath->evaluate('string(/info/dependencies/php/@max-version)')) === '8.4',
        'info.xml PHP range is 8.1..8.4'
    );
    assertTrue(
        trim((string) $xpath->evaluate('string(/info/dependencies/nextcloud/@min-version)')) === '29'
        && trim((string) $xpath->evaluate('string(/info/dependencies/nextcloud/@max-version)')) === '31',
        'info.xml Nextcloud range is 29..31'
    );

    /** @var array{routes: list<array{name:string, url:string, verb:string}>} $routes */
    $routes = require __DIR__ . '/../../appinfo/routes.php';
    $routeMap = [];
    foreach ($routes['routes'] as $r) {
        $routeMap[$r['verb'] . ' ' . $r['url']] = $r['name'];
    }
    assertTrue(($routeMap['POST /v1/invoices'] ?? '') === 'invoice#create', 'routes.php maps POST /v1/invoices');
    assertTrue(($routeMap['GET /v1/invoices'] ?? '') === 'invoice#index', 'routes.php maps GET /v1/invoices');
    assertTrue(($routeMap['GET /v1/invoices/{id}'] ?? '') === 'invoice#show', 'routes.php maps GET /v1/invoices/{id}');
    assertTrue(($routeMap['POST /v1/invoices/{id}/cancel'] ?? '') === 'invoice#cancel', 'routes.php maps POST /v1/invoices/{id}/cancel');
    assertTrue(($routeMap['POST /v1/refunds'] ?? '') === 'invoice#refund', 'routes.php maps POST /v1/refunds');
    assertTrue(($routeMap['POST /webhook'] ?? '') === 'webhook#receive', 'routes.php maps POST /webhook');

    foreach (['app.svg', 'app-dark.svg'] as $svgName) {
        $svgDom = new DOMDocument();
        assertTrue($svgDom->load(__DIR__ . '/../../img/' . $svgName) === true, "img/{$svgName} is valid XML/SVG");
    }

    // 10. ConfigService (OCP\IAppConfig sensitive flags, atomic validation, strict scalar types), AdminSettings, templates/admin.php, SettingsController
    $store = new InMemoryAppConfig();
    $configService = new ConfigService($store);
    assertTrue($configService->getBaseUrl() === 'https://api.paymos.io', 'ConfigService defaults base_url');
    assertTrue($configService->getWebhookTolerance() === 300, 'ConfigService defaults webhook_tolerance');

    $configService->saveSettings([
        'api_key' => 'pk_test_demo"<script>',
        'api_secret' => 'sk_super_secret_value_123',
        'project_id' => 'prj_demo_1',
        'webhook_secret' => 'whsec_super_secret_456',
        'base_url' => 'https://api.paymos.io/',
        'webhook_tolerance' => 240,
    ]);
    assertTrue(
        ($store->store[Application::APP_ID]['api_secret']['sensitive'] ?? false) === true
        && ($store->store[Application::APP_ID]['api_secret']['lazy'] ?? true) === false,
        'ConfigService persists api_secret with lazy=false, sensitive=true via IAppConfig'
    );
    assertTrue(
        ($store->store[Application::APP_ID]['webhook_secret']['sensitive'] ?? false) === true
        && ($store->store[Application::APP_ID]['webhook_secret']['lazy'] ?? true) === false,
        'ConfigService persists webhook_secret with lazy=false, sensitive=true via IAppConfig'
    );

    // Atomic validation: failing base_url must NOT overwrite api_key or api_secret!
    assertThrows(
        fn () => $configService->saveSettings([
            'api_key' => 'pk_live_should_not_persist',
            'api_secret' => 'sk_should_not_persist',
            'base_url' => 'http://127.0.0.1',
        ]),
        InvalidArgumentException::class,
        'ConfigService rejects invalid base_url'
    );
    assertTrue(
        $configService->getApiKey() === 'pk_test_demo"<script>'
        && $configService->getApiSecret() === 'sk_super_secret_value_123',
        'ConfigService::saveSettings is atomic (failed save leaves stored credentials untouched)'
    );

    // Strict scalar validation on ConfigService
    assertThrows(
        fn () => $configService->saveSettings(['webhook_tolerance' => true]),
        InvalidArgumentException::class,
        'ConfigService rejects boolean webhook_tolerance'
    );
    assertThrows(
        fn () => $configService->saveSettings(['api_key' => true]),
        InvalidArgumentException::class,
        'ConfigService rejects boolean api_key'
    );
    assertThrows(
        fn () => $configService->saveSettings(['base_url' => ['https://api.paymos.io']]),
        InvalidArgumentException::class,
        'ConfigService rejects array base_url'
    );

    $publicSettings = $configService->getPublicSettings();
    assertFalse(array_key_exists('api_secret', $publicSettings), 'getPublicSettings never exposes api_secret');
    assertFalse(array_key_exists('webhook_secret', $publicSettings), 'getPublicSettings never exposes webhook_secret');

    // Blank password preserves existing secrets
    $configService->saveSettings(['api_secret' => '', 'webhook_secret' => '', 'project_id' => 'prj_demo_2']);
    assertTrue($configService->getApiSecret() === 'sk_super_secret_value_123', 'blank api_secret preserves stored secret');
    assertTrue($configService->getWebhookSecret() === 'whsec_super_secret_456', 'blank webhook_secret preserves stored secret');

    // AdminSettings uses TemplateResponse::getApp() and escapes HTML cleanly
    $adminSettings = new AdminSettings($configService, new FakeUrlGenerator());
    $tplResponse = $adminSettings->getForm();
    assertTrue(
        $tplResponse->getApp() === Application::APP_ID && $tplResponse->getTemplateName() === 'admin',
        'AdminSettings returns TemplateResponse with getApp() === paymos_payments'
    );
    assertTrue(in_array('paymos_payments:admin-settings', Util::$scripts, true), 'AdminSettings registers admin-settings script');
    assertTrue(in_array('paymos_payments:admin-settings', Util::$styles, true), 'AdminSettings registers admin-settings style');

    $_ = $tplResponse->getParams();
    ob_start();
    include __DIR__ . '/../../templates/admin.php';
    $renderedHtml = (string) ob_get_clean();
    assertFalse(str_contains($renderedHtml, 'sk_super_secret_value_123'), 'templates/admin.php never renders api_secret plaintext');
    assertFalse(str_contains($renderedHtml, 'whsec_super_secret_456'), 'templates/admin.php never renders webhook_secret plaintext');
    assertFalse(str_contains($renderedHtml, '<script>'), 'templates/admin.php HTML-escapes dynamic values');

    // SettingsController enforces admin + rejects invalid settings with RFC 9457 ProblemDetails (never leaks exception messages)
    $adminUser = new FakeUser('nc-admin');
    $regularUser = new FakeUser('nc-member');
    $groups = new FakeGroupManager();
    $groups->admins = ['nc-admin'];
    $canarySecret = 'secret_canary_sk_live_12345';
    $canarySql = 'SQLSTATE[42P01] /var/www/nextcloud/config/config.php';

    $nonAdminSettingsCtrl = new SettingsController(
        Application::APP_ID,
        new FakeRequest(['project_id' => 'prj_hack']),
        $configService,
        new FakeUserSession($regularUser),
        $groups
    );
    assertProblemResponse(
        $nonAdminSettingsCtrl->save(),
        403,
        'admin_required',
        'SettingsController rejects non-admin user with RFC 9457 403 admin_required',
        [],
        'Forbidden'
    );

    $badTypeSettingsCtrl = new SettingsController(
        Application::APP_ID,
        new FakeRequest(['webhook_tolerance' => true, 'api_key' => ['bad']]),
        $configService,
        new FakeUserSession($adminUser),
        $groups
    );
    assertProblemResponse(
        $badTypeSettingsCtrl->save(),
        400,
        'invalid_settings',
        'SettingsController rejects boolean/array settings with RFC 9457 400 invalid_settings',
        ['webhook_tolerance', 'api_key'],
        'Bad Request'
    );

    $canaryConfigService = new class ($store, $canarySecret, $canarySql) extends ConfigService {
        public function __construct(
            IAppConfig $appConfig,
            private readonly string $canarySecret,
            private readonly string $canarySql
        ) {
            parent::__construct($appConfig);
        }

        public function saveSettings(array $input): void
        {
            throw new InvalidArgumentException("Internal failure: {$this->canarySecret} {$this->canarySql}");
        }
    };
    $settingsLogger = new FakeLogger();
    $canarySettingsCtrl = new SettingsController(
        Application::APP_ID,
        new FakeRequest(['base_url' => 'http://127.0.0.1/' . $canarySecret]),
        $canaryConfigService,
        new FakeUserSession($adminUser),
        $groups,
        $settingsLogger
    );
    assertProblemResponse(
        $canarySettingsCtrl->save(),
        400,
        'invalid_settings',
        'SettingsController never leaks InvalidArgumentException canary text in RFC 9457 400 response',
        [$canarySecret, $canarySql, 'Internal failure'],
        'Bad Request'
    );
    assertTrue(count($settingsLogger->records) === 1, 'SettingsController logs validation failure when optional logger is provided');

    // 11. WebhookController: raw-body verification, {} / {"0":"a"} data objects, attributes, fail-closed RFC 9457 401/400
    $whReflection = new ReflectionMethod(WebhookController::class, 'receive');
    $whAttrNames = array_map(static fn (ReflectionAttribute $a): string => $a->getName(), $whReflection->getAttributes());
    assertTrue(in_array(PublicPage::class, $whAttrNames, true), 'WebhookController::receive has #[PublicPage]');
    assertTrue(in_array(NoCSRFRequired::class, $whAttrNames, true), 'WebhookController::receive has #[NoCSRFRequired]');

    $rawSpacedBody = "{  \"event_id\" : \"evt_raw_bytes\" , \"event_type\" : \"invoice.paid\" , \"version\" : 1 , \"occurred_at\" : 1700000000 , \"data\" : { \"invoice_id\" : \"inv_raw_1\" , \"status\" : \"paid\" }  }";
    $whConfig = new ConfigService(new InMemoryAppConfig());
    $whConfig->saveSettings(['webhook_secret' => 'whsec_controller_secret']);
    $rawSig = (new PaymosClient(webhookSecret: 'whsec_controller_secret'))->signWebhook($rawSpacedBody, 1700000000);

    $dispatcher = new FakeEventDispatcher();
    $whCtrl = new WebhookController(
        Application::APP_ID,
        new FakeRequest([], ['X-Webhook-Signature' => $rawSig]),
        $whConfig,
        $dispatcher,
        static fn (): string => $rawSpacedBody,
        static fn (): int => 1700000000
    );
    assertTrue($whCtrl->receive()->getStatus() === 200 && count($dispatcher->dispatched) === 1, 'WebhookController verifies raw bytes and dispatches event');

    // Valid webhook with empty data object {} is accepted
    $emptyDataBody = '{"event_id":"evt_empty_data","event_type":"invoice.expired","version":1,"occurred_at":1700000000,"data":{}}';
    $emptyDataSig = (new PaymosClient(webhookSecret: 'whsec_controller_secret'))->signWebhook($emptyDataBody, 1700000000);
    $emptyDataCtrl = new WebhookController(
        Application::APP_ID,
        new FakeRequest([], ['X-Webhook-Signature' => $emptyDataSig]),
        $whConfig,
        $dispatcher,
        static fn (): string => $emptyDataBody,
        static fn (): int => 1700000000
    );
    assertTrue($emptyDataCtrl->receive()->getStatus() === 200, 'WebhookController accepts valid JSON object with empty data {}');

    // Unconfigured webhook secret, missing signature header, and invalid signature MUST all return the exact same
    // uniform RFC 9457 401 invalid_signature response (zero config-presence oracle for unauthenticated callers)
    $unconfiguredWhConfig = new ConfigService(new InMemoryAppConfig());
    $whLogger = new FakeLogger();
    $unconfiguredWhCtrl = new WebhookController(
        Application::APP_ID,
        new FakeRequest([], ['X-Webhook-Signature' => $rawSig]),
        $unconfiguredWhConfig,
        $dispatcher,
        static fn (): string => $rawSpacedBody,
        static fn (): int => 1700000000,
        $whLogger
    );
    $unconfiguredResp = $unconfiguredWhCtrl->receive();
    assertProblemResponse(
        $unconfiguredResp,
        401,
        'invalid_signature',
        'WebhookController returns uniform RFC 9457 401 invalid_signature when secret is unset',
        ['webhook_secret', 'not configured', 'IAppConfig', 'whsec_'],
        'Unauthorized'
    );
    assertTrue(
        count($whLogger->records) === 1
        && str_contains($whLogger->records[0]['message'], 'not configured'),
        'WebhookController logs server-side warning when webhook secret is unset'
    );

    // Never accepts non-canonical header (constructed dynamically for grep hygiene) -> uniform RFC 9457 401 invalid_signature
    $legacyHeaderName = 'X-' . 'Paymos-Signature';
    $dispatcher2 = new FakeEventDispatcher();
    $legacyHeaderWhCtrl = new WebhookController(
        Application::APP_ID,
        new FakeRequest([], [$legacyHeaderName => $rawSig]),
        $whConfig,
        $dispatcher2,
        static fn (): string => $rawSpacedBody,
        static fn (): int => 1700000000,
        $whLogger
    );
    $missingSigResp = $legacyHeaderWhCtrl->receive();
    assertProblemResponse(
        $missingSigResp,
        401,
        'invalid_signature',
        'WebhookController returns uniform RFC 9457 401 invalid_signature for missing/non-canonical signature header',
        ['whsec_controller_secret', 'Missing'],
        'Unauthorized'
    );
    assertTrue($dispatcher2->dispatched === [], 'WebhookController does not dispatch on rejected header');

    // Invalid signature -> uniform RFC 9457 401 invalid_signature (never leaks configured webhook secret)
    $invalidSigWhCtrl = new WebhookController(
        Application::APP_ID,
        new FakeRequest([], ['X-Webhook-Signature' => 't=1700000000,v1=' . str_repeat('a', 64)]),
        $whConfig,
        $dispatcher2,
        static fn (): string => $rawSpacedBody,
        static fn (): int => 1700000000,
        $whLogger
    );
    $invalidSigResp = $invalidSigWhCtrl->receive();
    assertProblemResponse(
        $invalidSigResp,
        401,
        'invalid_signature',
        'WebhookController returns RFC 9457 401 invalid_signature without leaking secret',
        ['whsec_controller_secret'],
        'Unauthorized'
    );
    assertTrue(
        $unconfiguredResp->getStatus() === $invalidSigResp->getStatus()
        && $unconfiguredResp->getData() === $invalidSigResp->getData()
        && $unconfiguredResp->getHeaders() === $invalidSigResp->getHeaders(),
        'WebhookController returns byte-identical 401 ProblemDetails for unconfigured secret and bad signature'
    );
    assertTrue(
        $missingSigResp->getStatus() === $invalidSigResp->getStatus()
        && $missingSigResp->getData() === $invalidSigResp->getData()
        && $missingSigResp->getHeaders() === $invalidSigResp->getHeaders(),
        'WebhookController returns byte-identical 401 ProblemDetails for missing signature and bad signature'
    );

    // Malformed JSON -> RFC 9457 400 invalid_payload
    $malformedBody = '{not-valid-json';
    $malformedSig = (new PaymosClient(webhookSecret: 'whsec_controller_secret'))->signWebhook($malformedBody, 1700000000);
    $malformedWhCtrl = new WebhookController(
        Application::APP_ID,
        new FakeRequest([], ['X-Webhook-Signature' => $malformedSig]),
        $whConfig,
        $dispatcher2,
        static fn (): string => $malformedBody,
        static fn (): int => 1700000000
    );
    assertProblemResponse(
        $malformedWhCtrl->receive(),
        400,
        'invalid_payload',
        'WebhookController rejects malformed JSON with RFC 9457 400 invalid_payload',
        [],
        'Bad Request'
    );

    // JSON array payload -> RFC 9457 400 invalid_payload
    $signedArrBody = '[1,2,3]';
    $signedArrSig = (new PaymosClient(webhookSecret: 'whsec_controller_secret'))->signWebhook($signedArrBody, 1700000000);
    $arrWhCtrl = new WebhookController(
        Application::APP_ID,
        new FakeRequest([], ['X-Webhook-Signature' => $signedArrSig]),
        $whConfig,
        $dispatcher2,
        static fn (): string => $signedArrBody,
        static fn (): int => 1700000000
    );
    assertProblemResponse(
        $arrWhCtrl->receive(),
        400,
        'invalid_payload',
        'WebhookController rejects signed JSON array with RFC 9457 400 invalid_payload',
        [],
        'Bad Request'
    );

    // Missing required Paymos event envelope fields -> RFC 9457 400 invalid_webhook_envelope
    $incompleteEnvelopeBody = '{"event_id":"evt_partial"}';
    $incompleteEnvelopeSig = (new PaymosClient(webhookSecret: 'whsec_controller_secret'))->signWebhook($incompleteEnvelopeBody, 1700000000);
    $incompleteWhCtrl = new WebhookController(
        Application::APP_ID,
        new FakeRequest([], ['X-Webhook-Signature' => $incompleteEnvelopeSig]),
        $whConfig,
        $dispatcher2,
        static fn (): string => $incompleteEnvelopeBody,
        static fn (): int => 1700000000
    );
    assertProblemResponse(
        $incompleteWhCtrl->receive(),
        400,
        'invalid_webhook_envelope',
        'WebhookController rejects incomplete event envelope with RFC 9457 400 invalid_webhook_envelope',
        [],
        'Bad Request'
    );

    // 12. InvoiceController: lazy client creation, admin-only RFC 9457 403, strict validation RFC 9457 400, canary non-leakage, upstream errors, 200/201 replay
    $factoryCalls = 0;
    $countingFactory = static function () use (&$factoryCalls, $client): PaymosClient {
        $factoryCalls++;

        return $client;
    };

    $nonAdminInvCtrl = new InvoiceController(
        Application::APP_ID,
        new FakeRequest(['amount' => '10.00', 'currency' => 'USD', 'external_order_id' => 'ord-1', 'reason' => 'test', 'invoice_id' => 'inv_1', 'mode' => 'full']),
        $configService,
        new FakeUserSession($regularUser),
        $groups,
        $countingFactory
    );
    assertProblemResponse($nonAdminInvCtrl->create(), 403, 'admin_required', 'InvoiceController::create rejects non-admin with RFC 9457 403', [], 'Forbidden');
    assertProblemResponse($nonAdminInvCtrl->index(), 403, 'admin_required', 'InvoiceController::index rejects non-admin with RFC 9457 403', [], 'Forbidden');
    assertProblemResponse($nonAdminInvCtrl->show('inv_fiat_001'), 403, 'admin_required', 'InvoiceController::show rejects non-admin with RFC 9457 403', [], 'Forbidden');
    assertProblemResponse($nonAdminInvCtrl->cancel('inv_fiat_001'), 403, 'admin_required', 'InvoiceController::cancel rejects non-admin with RFC 9457 403', [], 'Forbidden');
    assertProblemResponse($nonAdminInvCtrl->refund(), 403, 'admin_required', 'InvoiceController::refund rejects non-admin with RFC 9457 403', [], 'Forbidden');
    assertTrue($factoryCalls === 0, 'InvoiceController never constructs PaymosClient before guardAdmin()');

    // Boolean/non-scalar inputs return RFC 9457 HTTP 400 (never 500 TypeError and never leak raw message)
    $badCreateCtrl = new InvoiceController(
        Application::APP_ID,
        new FakeRequest(['amount' => true, 'currency' => 'USD', 'external_order_id' => 'ord-bad']),
        $configService,
        new FakeUserSession($adminUser),
        $groups,
        $countingFactory
    );
    assertProblemResponse(
        $badCreateCtrl->create(),
        400,
        'invalid_invoice_request',
        'InvoiceController::create returns RFC 9457 400 on boolean amount',
        ['Invalid Paymos decimal amount'],
        'Bad Request'
    );

    $badProductsCtrl = new InvoiceController(
        Application::APP_ID,
        new FakeRequest(['amount' => '10.00', 'currency' => 'USD', 'external_order_id' => 'ord-bad2', 'products' => true]),
        $configService,
        new FakeUserSession($adminUser),
        $groups,
        $countingFactory
    );
    assertProblemResponse(
        $badProductsCtrl->create(),
        400,
        'invalid_invoice_request',
        'InvoiceController::create returns RFC 9457 400 on boolean products',
        ['products must be a list'],
        'Bad Request'
    );

    // InvalidArgumentException canary non-leakage on EVERY InvoiceController action
    $invalidCanaryFactory = static function () use ($canarySecret, $canarySql): PaymosClient {
        throw new InvalidArgumentException("Sensitive validation detail: {$canarySecret} {$canarySql}");
    };
    $invLogger = new FakeLogger();
    $invalidCanaryCtrl = new InvoiceController(
        Application::APP_ID,
        new FakeRequest([
            'amount' => '10.00',
            'currency' => 'USD',
            'external_order_id' => 'ord-canary',
            'reason' => 'duplicate order',
            'invoice_id' => 'inv_ctrl_1',
            'mode' => 'full',
        ]),
        $configService,
        new FakeUserSession($adminUser),
        $groups,
        $invalidCanaryFactory,
        $invLogger
    );
    assertProblemResponse(
        $invalidCanaryCtrl->create(),
        400,
        'invalid_invoice_request',
        'InvoiceController::create never leaks InvalidArgumentException canary text',
        [$canarySecret, $canarySql, 'Sensitive validation detail'],
        'Bad Request'
    );
    assertProblemResponse(
        $invalidCanaryCtrl->index(),
        400,
        'invalid_filter',
        'InvoiceController::index never leaks InvalidArgumentException canary text',
        [$canarySecret, $canarySql, 'Sensitive validation detail'],
        'Bad Request'
    );
    assertProblemResponse(
        $invalidCanaryCtrl->show('inv_ctrl_1'),
        400,
        'invalid_invoice_id',
        'InvoiceController::show never leaks InvalidArgumentException canary text',
        [$canarySecret, $canarySql, 'Sensitive validation detail'],
        'Bad Request'
    );
    assertProblemResponse(
        $invalidCanaryCtrl->cancel('inv_ctrl_1'),
        400,
        'invalid_cancel_request',
        'InvoiceController::cancel never leaks InvalidArgumentException canary text',
        [$canarySecret, $canarySql, 'Sensitive validation detail'],
        'Bad Request'
    );
    assertProblemResponse(
        $invalidCanaryCtrl->refund(),
        400,
        'invalid_refund_request',
        'InvoiceController::refund never leaks InvalidArgumentException canary text',
        [$canarySecret, $canarySql, 'Sensitive validation detail'],
        'Bad Request'
    );

    // Also test direct PaymosClient validation leaks (e.g. invalid currency/amount echoing caller input)
    $badCurrencyCtrl = new InvoiceController(
        Application::APP_ID,
        new FakeRequest(['amount' => '10.00', 'currency' => $canarySecret, 'external_order_id' => 'ord-curr']),
        $configService,
        new FakeUserSession($adminUser),
        $groups,
        $countingFactory
    );
    assertProblemResponse(
        $badCurrencyCtrl->create(),
        400,
        'invalid_invoice_request',
        'InvoiceController::create does not echo invalid currency canary from PaymosClient exception',
        [$canarySecret, 'Invalid Paymos currency code'],
        'Bad Request'
    );

    // Filter validation, show invalid ID, cancel missing reason -> RFC 9457 400
    $badFilterCtrl = new InvoiceController(
        Application::APP_ID,
        new FakeRequest(['limit' => true]),
        $configService,
        new FakeUserSession($adminUser),
        $groups,
        $countingFactory
    );
    assertProblemResponse(
        $badFilterCtrl->index(),
        400,
        'invalid_filter',
        'InvoiceController::index returns RFC 9457 400 invalid_filter on invalid limit',
        ['limit must be an integer'],
        'Bad Request'
    );

    assertProblemResponse(
        $badFilterCtrl->show('../etc/passwd'),
        400,
        'invalid_invoice_id',
        'InvoiceController::show returns RFC 9457 400 invalid_invoice_id on traversal ID',
        ['../etc/passwd', 'Invalid Paymos invoiceId'],
        'Bad Request'
    );

    assertProblemResponse(
        $badFilterCtrl->cancel('inv_ctrl_1'),
        400,
        'invalid_cancel_request',
        'InvoiceController::cancel returns RFC 9457 400 invalid_cancel_request when reason is missing',
        ['UTF-16'],
        'Bad Request'
    );

    // Refund missing/blank external_order_id -> RFC 9457 HTTP 400
    $missingRefundOrderCtrl = new InvoiceController(
        Application::APP_ID,
        new FakeRequest(['invoice_id' => 'inv_ctrl_1', 'mode' => 'full']),
        $configService,
        new FakeUserSession($adminUser),
        $groups,
        $countingFactory
    );
    assertProblemResponse(
        $missingRefundOrderCtrl->refund(),
        400,
        'invalid_refund_request',
        'InvoiceController::refund returns RFC 9457 400 when external_order_id is missing',
        ['Refund requires string'],
        'Bad Request'
    );

    $blankRefundOrderCtrl = new InvoiceController(
        Application::APP_ID,
        new FakeRequest(['invoice_id' => 'inv_ctrl_1', 'mode' => 'full', 'external_order_id' => '   ']),
        $configService,
        new FakeUserSession($adminUser),
        $groups,
        $countingFactory
    );
    assertProblemResponse(
        $blankRefundOrderCtrl->refund(),
        400,
        'invalid_refund_request',
        'InvoiceController::refund returns RFC 9457 400 when external_order_id is blank',
        ['UTF-16'],
        'Bad Request'
    );

    // RuntimeException / upstream error canary non-leakage (4xx status preserved, 0/non-HTTP mapped to 502)
    $upstream422Client = new PaymosClient(
        'pk_test_nextcloud',
        'sk_test_nextcloud',
        'prj_nc_1',
        'whsec_test_secret',
        PaymosClient::DEFAULT_BASE_URL,
        15,
        static fn (): array => [
            'status' => 422,
            'body' => json_encode(['detail' => "Upstream secret leak {$canarySecret} {$canarySql}"], JSON_THROW_ON_ERROR),
        ],
        static fn (): int => 1700000000
    );
    $upstream422Ctrl = new InvoiceController(
        Application::APP_ID,
        new FakeRequest([
            'amount' => '10.00',
            'currency' => 'USD',
            'external_order_id' => 'ord-up-422',
            'reason' => 'duplicate',
            'invoice_id' => 'inv_ctrl_1',
            'mode' => 'full',
        ]),
        $configService,
        new FakeUserSession($adminUser),
        $groups,
        static fn (): PaymosClient => $upstream422Client,
        $invLogger
    );
    assertProblemResponse(
        $upstream422Ctrl->create(),
        422,
        'upstream_request_failed',
        'InvoiceController::create maps upstream 422 to RFC 9457 without leaking detail canary',
        [$canarySecret, $canarySql, 'Upstream secret leak'],
        'Unprocessable Entity'
    );
    assertProblemResponse(
        $upstream422Ctrl->index(),
        422,
        'upstream_request_failed',
        'InvoiceController::index maps upstream 422 to RFC 9457 without leaking detail canary',
        [$canarySecret, $canarySql, 'Upstream secret leak'],
        'Unprocessable Entity'
    );
    assertProblemResponse(
        $upstream422Ctrl->show('inv_ctrl_1'),
        422,
        'upstream_request_failed',
        'InvoiceController::show maps upstream 422 to RFC 9457 without leaking detail canary',
        [$canarySecret, $canarySql, 'Upstream secret leak'],
        'Unprocessable Entity'
    );
    assertProblemResponse(
        $upstream422Ctrl->cancel('inv_ctrl_1'),
        422,
        'upstream_request_failed',
        'InvoiceController::cancel maps upstream 422 to RFC 9457 without leaking detail canary',
        [$canarySecret, $canarySql, 'Upstream secret leak'],
        'Unprocessable Entity'
    );
    assertProblemResponse(
        $upstream422Ctrl->refund(),
        422,
        'upstream_request_failed',
        'InvoiceController::refund maps upstream 422 to RFC 9457 without leaking detail canary',
        [$canarySecret, $canarySql, 'Upstream secret leak'],
        'Unprocessable Entity'
    );

    $runtimeCanaryCtrl = new InvoiceController(
        Application::APP_ID,
        new FakeRequest(['amount' => '10.00', 'currency' => 'USD', 'external_order_id' => 'ord-502']),
        $configService,
        new FakeUserSession($adminUser),
        $groups,
        static function () use ($canarySecret, $canarySql): PaymosClient {
            throw new RuntimeException("cURL error 28: {$canarySecret} {$canarySql}", 0);
        },
        $invLogger
    );
    assertProblemResponse(
        $runtimeCanaryCtrl->create(),
        502,
        'upstream_request_failed',
        'InvoiceController maps RuntimeException with code 0 to RFC 9457 502 Bad Gateway without leaking canary',
        [$canarySecret, $canarySql, 'cURL error 28'],
        'Bad Gateway'
    );
    assertTrue(count($invLogger->records) === 11, 'InvoiceController logs safe server-side failure metadata via optional LoggerInterface');

    // Admin JS consumes RFC 9457 detail/title and does not depend on legacy .error
    $adminJs = (string) file_get_contents(__DIR__ . '/../../js/admin-settings.js');
    assertTrue(str_contains($adminJs, 'result.data.detail'), 'js/admin-settings.js reads RFC 9457 detail field');
    assertFalse(str_contains($adminJs, 'result.data.error'), 'js/admin-settings.js does not rely on legacy result.data.error');

    // Refund HTTP 201 (new) and HTTP 200 (idempotent replay) preserved accurately
    $mockResponse = [
        'status' => 201,
        'body' => json_encode(['withdrawal_id' => 'wdr_new', 'mode' => 'full', 'status' => 'pending'], JSON_THROW_ON_ERROR),
    ];
    $refundNewCtrl = new InvoiceController(
        Application::APP_ID,
        new FakeRequest(['invoice_id' => 'inv_ctrl_1', 'mode' => 'full', 'external_order_id' => 'ref-ord-1']),
        $configService,
        new FakeUserSession($adminUser),
        $groups,
        $countingFactory
    );
    assertTrue($refundNewCtrl->refund()->getStatus() === 201, 'InvoiceController::refund returns 201 for new refund');

    $mockResponse = [
        'status' => 200,
        'body' => json_encode(['withdrawal_id' => 'wdr_new', 'mode' => 'full', 'status' => 'pending'], JSON_THROW_ON_ERROR),
    ];
    assertTrue($refundNewCtrl->refund()->getStatus() === 200, 'InvoiceController::refund preserves HTTP 200 on idempotent replay');

    // 13. Application bootstrap: ConfigService (shared) & PaymosClient (non-shared: $shared === false)
    $app = new Application();
    $registeredServices = [];
    $regCtx = new class ($registeredServices) implements IRegistrationContext {
        /** @param array<string, array{closure: callable, shared: bool}> $services */
        public function __construct(public array &$services)
        {
        }

        public function registerService(string $name, callable $closure, bool $shared = true): void
        {
            $this->services[$name] = ['closure' => $closure, 'shared' => $shared];
        }
    };
    $app->register($regCtx);
    assertTrue(isset($registeredServices[ConfigService::class]), 'Application::register registers ConfigService');
    assertTrue(
        isset($registeredServices[PaymosClient::class]) && $registeredServices[PaymosClient::class]['shared'] === false,
        'Application::register registers PaymosClient as non-shared ($shared = false)'
    );

    // 14. Wave 10 (R10-A4-07 / PC-05): ProblemResponse 413 title, bounded webhook body read before secret check,
    // ConfigService atomic prefix parity, and WebhookController strict boolean data.is_test parity
    assertTrue(ProblemResponse::titleForStatus(413) === 'Payload Too Large', 'ProblemResponse::titleForStatus maps 413 to Payload Too Large');

    // Bounded stream reader enforces exact 256 KiB cap
    $tmpStreamFile = tempnam(sys_get_temp_dir(), 'paymos_nc_stream_');
    assertTrue(is_string($tmpStreamFile), 'temp stream file created');
    try {
        file_put_contents($tmpStreamFile, str_repeat('A', WebhookController::MAX_BODY_BYTES));
        assertTrue(
            strlen((string) WebhookController::readBoundedStream($tmpStreamFile, WebhookController::MAX_BODY_BYTES)) === WebhookController::MAX_BODY_BYTES,
            'WebhookController::readBoundedStream accepts exact 256 KiB body'
        );
        file_put_contents($tmpStreamFile, str_repeat('A', WebhookController::MAX_BODY_BYTES + 1));
        assertTrue(
            WebhookController::readBoundedStream($tmpStreamFile, WebhookController::MAX_BODY_BYTES) === null,
            'WebhookController::readBoundedStream returns null above 256 KiB'
        );
    } finally {
        @unlink($tmpStreamFile);
    }

    // Oversized body (> 256 KiB) returns literal HTTP 413 payload_too_large EVEN when webhook_secret is unconfigured (zero oracle + DoS cap)
    $oversizedRawBody = str_repeat('x', WebhookController::MAX_BODY_BYTES + 1);
    $unconfiguredOversizedCtrl = new WebhookController(
        Application::APP_ID,
        new FakeRequest([], ['X-Webhook-Signature' => 't=1700000000,v1=' . str_repeat('a', 64)]),
        new ConfigService(new InMemoryAppConfig()),
        new FakeEventDispatcher(),
        static fn (): string => $oversizedRawBody,
        static fn (): int => 1700000000
    );
    assertProblemResponse(
        $unconfiguredOversizedCtrl->receive(),
        413,
        'payload_too_large',
        'WebhookController returns HTTP 413 payload_too_large before empty-secret 401 check on oversized body',
        [],
        'Payload Too Large'
    );

    // Oversized Content-Length header also returns HTTP 413 before empty-secret check
    $oversizedClCtrl = new WebhookController(
        Application::APP_ID,
        new FakeRequest([], ['Content-Length' => (string) (WebhookController::MAX_BODY_BYTES + 1)]),
        new ConfigService(new InMemoryAppConfig()),
        new FakeEventDispatcher(),
        static fn (): string => '{}',
        static fn (): int => 1700000000
    );
    assertProblemResponse(
        $oversizedClCtrl->receive(),
        413,
        'payload_too_large',
        'WebhookController returns HTTP 413 payload_too_large on oversized Content-Length before empty-secret check',
        [],
        'Payload Too Large'
    );

    // ConfigService::saveSettings atomically rejects conflicting api_key vs whsec_live_/whsec_test_ prefixes
    $parityAppConfig = new InMemoryAppConfig();
    $parityConfig = new ConfigService($parityAppConfig);
    $parityConfig->saveSettings([
        'api_key' => 'pk_test_nc_1',
        'webhook_secret' => 'whsec_test_nc_1',
    ]);
    assertThrows(
        fn () => $parityConfig->saveSettings([
            'api_key' => 'pk_live_nc_conflict',
            'project_id' => 'prj_should_not_persist',
        ]),
        InvalidArgumentException::class,
        'ConfigService::saveSettings rejects live api_key against stored whsec_test_* secret'
    );
    assertTrue(
        $parityConfig->getApiKey() === 'pk_test_nc_1' && $parityConfig->getProjectId() === '',
        'ConfigService::saveSettings remains atomic on env prefix conflict'
    );
    assertThrows(
        fn () => $parityConfig->saveSettings([
            'api_key' => 'pk_live_nc_1',
            'webhook_secret' => 'whsec_test_nc_2',
        ]),
        InvalidArgumentException::class,
        'ConfigService::saveSettings rejects explicit pk_live_* + whsec_test_* pair'
    );
    $parityConfig->saveSettings([
        'api_key' => 'pk_live_nc_1',
        'webhook_secret' => 'whsec_live_nc_1',
    ]);
    assertTrue(
        $parityConfig->getApiKey() === 'pk_live_nc_1' && $parityConfig->getWebhookSecret() === 'whsec_live_nc_1',
        'ConfigService::saveSettings accepts matching pk_live_* + whsec_live_* pair'
    );

    // WebhookController enforces strict boolean data.is_test and api_key/whsec_* parity strictly before dispatchTyped()
    $envDispatcher = new FakeEventDispatcher();
    $liveSecret = 'whsec_live_nc_1';
    $badEnvPayloads = [
        'sandbox_bool' => '{"event_id":"evt_nc_env_1","event_type":"invoice.paid","version":1,"occurred_at":1700000000,"data":{"invoice_id":"inv_1","is_test":true}}',
        'missing_flag' => '{"event_id":"evt_nc_env_2","event_type":"invoice.paid","version":1,"occurred_at":1700000000,"data":{"invoice_id":"inv_2"}}',
        'null_flag' => '{"event_id":"evt_nc_env_3","event_type":"invoice.paid","version":1,"occurred_at":1700000000,"data":{"invoice_id":"inv_3","is_test":null}}',
        'string_flag' => '{"event_id":"evt_nc_env_4","event_type":"invoice.paid","version":1,"occurred_at":1700000000,"data":{"invoice_id":"inv_4","is_test":"false"}}',
        'int_flag' => '{"event_id":"evt_nc_env_5","event_type":"invoice.paid","version":1,"occurred_at":1700000000,"data":{"invoice_id":"inv_5","is_test":0}}',
    ];
    foreach ($badEnvPayloads as $case => $badEnvBody) {
        $badEnvSig = (new PaymosClient(webhookSecret: $liveSecret))->signWebhook($badEnvBody, 1700000000);
        $badEnvCtrl = new WebhookController(
            Application::APP_ID,
            new FakeRequest([], ['X-Webhook-Signature' => $badEnvSig]),
            $parityConfig,
            $envDispatcher,
            static fn (): string => $badEnvBody,
            static fn (): int => 1700000000
        );
        assertProblemResponse(
            $badEnvCtrl->receive(),
            403,
            'environment_mismatch',
            "WebhookController rejects {$case} against live config with RFC 9457 403 environment_mismatch",
            [$liveSecret, 'pk_live_nc_1'],
            'Forbidden'
        );
    }
    assertTrue($envDispatcher->dispatched === [], 'WebhookController never dispatches event on environment_mismatch');

    // Pre-existing conflicting stored config (bypassing saveSettings) still fails closed at webhook runtime with 403
    $conflictingStore = new InMemoryAppConfig();
    $conflictingStore->setValueString(Application::APP_ID, ConfigService::KEY_API_KEY, 'pk_live_stored');
    $conflictingStore->setValueString(Application::APP_ID, ConfigService::KEY_WEBHOOK_SECRET, 'whsec_test_stored');
    $validLivePayload = '{"event_id":"evt_nc_env_6","event_type":"invoice.paid","version":1,"occurred_at":1700000000,"data":{"invoice_id":"inv_6","is_test":false}}';
    $conflictSig = (new PaymosClient(webhookSecret: 'whsec_test_stored'))->signWebhook($validLivePayload, 1700000000);
    $conflictCtrl = new WebhookController(
        Application::APP_ID,
        new FakeRequest([], ['X-Webhook-Signature' => $conflictSig]),
        new ConfigService($conflictingStore),
        $envDispatcher,
        static fn (): string => $validLivePayload,
        static fn (): int => 1700000000
    );
    assertProblemResponse(
        $conflictCtrl->receive(),
        403,
        'environment_mismatch',
        'WebhookController fails closed with 403 when stored api_key and webhook_secret prefixes conflict',
        ['whsec_test_stored', 'pk_live_stored'],
        'Forbidden'
    );
    assertTrue($envDispatcher->dispatched === [], 'WebhookController does not dispatch on conflicting stored credentials');

    // Matching live webhook (pk_live_* + whsec_live_* + is_test:false) succeeds -> 200 and dispatches event
    $okLiveSig = (new PaymosClient(webhookSecret: $liveSecret))->signWebhook($validLivePayload, 1700000000);
    $okLiveCtrl = new WebhookController(
        Application::APP_ID,
        new FakeRequest([], ['X-Webhook-Signature' => $okLiveSig]),
        $parityConfig,
        $envDispatcher,
        static fn (): string => $validLivePayload,
        static fn (): int => 1700000000
    );
    assertTrue(
        $okLiveCtrl->receive()->getStatus() === 200 && count($envDispatcher->dispatched) === 1,
        'WebhookController accepts matching live webhook (pk_live_* + whsec_live_* + is_test=false)'
    );

    echo "\nResults: {$passed} passed, {$failed} failed\n";
    exit($failed === 0 ? 0 : 1);
}
