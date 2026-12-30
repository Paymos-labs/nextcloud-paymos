<?php

declare(strict_types=1);

namespace OCA\PaymosPayments\Controller;

use Closure;
use OCA\PaymosPayments\Event\WebhookReceivedEvent;
use OCA\PaymosPayments\Service\ConfigService;
use OCA\PaymosPayments\Service\PaymosClient;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataResponse;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IRequest;
use Psr\Log\LoggerInterface;
use stdClass;

/**
 * Public webhook receiver for Paymos notifications (`POST /apps/paymos_payments/webhook`).
 *
 * Reads the exact raw HTTP request body before JSON decoding, verifies the canonical
 * `X-Webhook-Signature` header (`t={unix},v1={hex}`) fail-closed with dual-`v1` secret
 * rotation and replay window checks, and dispatches `WebhookReceivedEvent` on Nextcloud's
 * event bus for downstream apps.
 */
class WebhookController extends Controller
{
    /** Maximum accepted incoming webhook body size (256 KiB). */
    public const MAX_BODY_BYTES = PaymosClient::MAX_WEBHOOK_BODY_BYTES;

    public function __construct(
        string $appName,
        IRequest $request,
        private readonly ConfigService $configService,
        private readonly IEventDispatcher $eventDispatcher,
        private readonly ?Closure $rawBodyReader = null,
        private readonly ?Closure $clock = null,
        private readonly ?LoggerInterface $logger = null
    ) {
        parent::__construct($appName, $request);
    }

    #[PublicPage]
    #[NoCSRFRequired]
    public function receive(): DataResponse
    {
        // Bound payload size BEFORE checking webhookSecret configuration to prevent memory DoS
        // and preserve zero secret-presence oracle even on unconfigured installations.
        $contentLength = trim($this->request->getHeader('Content-Length'));
        if ($contentLength !== '' && ctype_digit($contentLength)) {
            $parsedLength = filter_var($contentLength, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 0, 'max_range' => self::MAX_BODY_BYTES],
            ]);
            if ($parsedLength === false) {
                return $this->payloadTooLargeResponse();
            }
        }

        // Read exact raw bytes bounded to MAX_BODY_BYTES prior to any JSON parsing or secret checks.
        if ($this->rawBodyReader !== null) {
            $rawBody = (string) ($this->rawBodyReader)();
            if (strlen($rawBody) > self::MAX_BODY_BYTES) {
                return $this->payloadTooLargeResponse();
            }
        } else {
            $rawBody = self::readBoundedStream('php://input', self::MAX_BODY_BYTES);
            if ($rawBody === null) {
                return $this->payloadTooLargeResponse();
            }
        }

        $webhookSecret = $this->configService->getWebhookSecret();
        if ($webhookSecret === '') {
            $this->logger?->warning('Paymos webhook rejected: webhook verification is not configured', [
                'app' => $this->appName,
                'status' => Http::STATUS_UNAUTHORIZED,
            ]);

            return $this->invalidSignatureResponse();
        }

        // Only accept the canonical X-Webhook-Signature header.
        $signatureHeader = trim($this->request->getHeader('X-Webhook-Signature'));
        if ($signatureHeader === '') {
            $this->logger?->warning('Paymos webhook rejected: missing X-Webhook-Signature header', [
                'app' => $this->appName,
                'status' => Http::STATUS_UNAUTHORIZED,
            ]);

            return $this->invalidSignatureResponse();
        }

        $tolerance = $this->configService->getWebhookTolerance();
        $now = $this->clock !== null ? (int) ($this->clock)() : null;
        $verifier = new PaymosClient(
            webhookSecret: $webhookSecret,
            clock: $this->clock
        );

        if (!$verifier->verifyWebhook($rawBody, $signatureHeader, $tolerance, $now, $webhookSecret)) {
            $this->logger?->warning('Paymos webhook rejected: invalid signature', [
                'app' => $this->appName,
                'status' => Http::STATUS_UNAUTHORIZED,
            ]);

            return $this->invalidSignatureResponse();
        }

        $asObject = json_decode($rawBody, false);
        if (json_last_error() !== JSON_ERROR_NONE || !($asObject instanceof stdClass)) {
            return ProblemResponse::create(
                Http::STATUS_BAD_REQUEST,
                'invalid_payload',
                'Bad Request',
                'Webhook payload must be a valid JSON object.'
            );
        }

        $decoded = json_decode($rawBody, true);
        if (!is_array($decoded)) {
            return ProblemResponse::create(
                Http::STATUS_BAD_REQUEST,
                'invalid_payload',
                'Bad Request',
                'Webhook payload must be a valid JSON object.'
            );
        }

        $eventId = is_string($decoded['event_id'] ?? null) ? trim($decoded['event_id']) : '';
        $eventType = is_string($decoded['event_type'] ?? null) ? trim($decoded['event_type']) : '';
        $version = $decoded['version'] ?? null;
        $occurredAt = $decoded['occurred_at'] ?? null;
        $hasObjectData = isset($asObject->data) && ($asObject->data instanceof stdClass) && is_array($decoded['data'] ?? null);

        if (
            $eventId === ''
            || $eventType === ''
            || !is_int($version)
            || $version < 1
            || !is_int($occurredAt)
            || $occurredAt < 0
            || !$hasObjectData
        ) {
            return ProblemResponse::create(
                Http::STATUS_BAD_REQUEST,
                'invalid_webhook_envelope',
                'Bad Request',
                'Webhook payload is missing required Paymos event envelope fields.'
            );
        }

        // Enforce environment parity (api_key vs whsec_live_/whsec_test_ + strict boolean data.is_test)
        // strictly BEFORE dispatching WebhookReceivedEvent to downstream apps.
        $apiKey = $this->configService->getApiKey();
        if (!PaymosClient::isWebhookEnvironmentValid($decoded, $apiKey, $webhookSecret)) {
            $this->logger?->warning('Paymos webhook rejected: environment mismatch', [
                'app' => $this->appName,
                'status' => Http::STATUS_FORBIDDEN,
            ]);

            return ProblemResponse::create(
                Http::STATUS_FORBIDDEN,
                'environment_mismatch',
                ProblemResponse::titleForStatus(Http::STATUS_FORBIDDEN),
                'Webhook payload environment does not match configured Paymos environment.'
            );
        }

        $event = new WebhookReceivedEvent(
            $eventId,
            $eventType,
            $version,
            $occurredAt,
            $decoded,
            $rawBody
        );

        $this->eventDispatcher->dispatchTyped($event);

        return new DataResponse([
            'received' => true,
            'event_id' => $eventId,
            'event_type' => $eventType,
        ], Http::STATUS_OK);
    }

    /**
     * Read an input stream bounded to $maxBytes without buffering unbounded payloads.
     * Returns null when the stream exceeds $maxBytes.
     */
    public static function readBoundedStream(
        string $uri = 'php://input',
        int $maxBytes = self::MAX_BODY_BYTES
    ): ?string {
        $fh = @fopen($uri, 'rb');
        if ($fh === false) {
            return '';
        }

        try {
            $buffer = '';
            $limit = max(0, $maxBytes) + 1;
            $bytesRead = 0;

            while (!feof($fh) && $bytesRead < $limit) {
                $chunk = fread($fh, min(8192, $limit - $bytesRead));
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $buffer .= $chunk;
                $bytesRead += strlen($chunk);
            }

            return $bytesRead > $maxBytes ? null : $buffer;
        } finally {
            fclose($fh);
        }
    }

    /**
     * Uniform 413 response when raw request body exceeds MAX_BODY_BYTES.
     */
    private function payloadTooLargeResponse(): DataResponse
    {
        return ProblemResponse::create(
            413,
            'payload_too_large',
            ProblemResponse::titleForStatus(413),
            'Webhook payload exceeds maximum permitted size.'
        );
    }

    /**
     * Uniform 401 response for unconfigured secret, missing header, and invalid signature
     * so unauthenticated callers cannot probe server webhook secret configuration state.
     */
    private function invalidSignatureResponse(): DataResponse
    {
        return ProblemResponse::create(
            Http::STATUS_UNAUTHORIZED,
            'invalid_signature',
            'Unauthorized',
            'Invalid webhook signature.'
        );
    }
}
