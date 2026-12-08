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
    public function __construct(
        string $appName,
        IRequest $request,
        private readonly ConfigService $configService,
        private readonly IEventDispatcher $eventDispatcher,
        private readonly ?Closure $rawBodyReader = null,
        private readonly ?Closure $clock = null
    ) {
        parent::__construct($appName, $request);
    }

    #[PublicPage]
    #[NoCSRFRequired]
    public function receive(): DataResponse
    {
        $webhookSecret = $this->configService->getWebhookSecret();
        if ($webhookSecret === '') {
            return new DataResponse(['error' => 'Webhook secret is not configured.'], Http::STATUS_UNAUTHORIZED);
        }

        // Read exact raw bytes prior to any JSON parsing.
        $rawBody = $this->rawBodyReader !== null
            ? (string) ($this->rawBodyReader)()
            : (string) file_get_contents('php://input');

        // Only accept the canonical X-Webhook-Signature header.
        $signatureHeader = trim($this->request->getHeader('X-Webhook-Signature'));
        if ($signatureHeader === '') {
            return new DataResponse(['error' => 'Missing X-Webhook-Signature header.'], Http::STATUS_UNAUTHORIZED);
        }

        $tolerance = $this->configService->getWebhookTolerance();
        $now = $this->clock !== null ? (int) ($this->clock)() : null;
        $verifier = new PaymosClient(
            webhookSecret: $webhookSecret,
            clock: $this->clock
        );

        if (!$verifier->verifyWebhook($rawBody, $signatureHeader, $tolerance, $now, $webhookSecret)) {
            return new DataResponse(['error' => 'Invalid webhook signature.'], Http::STATUS_UNAUTHORIZED);
        }

        $asObject = json_decode($rawBody, false);
        if (json_last_error() !== JSON_ERROR_NONE || !($asObject instanceof stdClass)) {
            return new DataResponse(['error' => 'Webhook payload must be a valid JSON object.'], Http::STATUS_BAD_REQUEST);
        }

        $decoded = json_decode($rawBody, true);
        if (!is_array($decoded)) {
            return new DataResponse(['error' => 'Webhook payload must be a valid JSON object.'], Http::STATUS_BAD_REQUEST);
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
            return new DataResponse(['error' => 'Webhook payload is missing required Paymos event envelope fields.'], Http::STATUS_BAD_REQUEST);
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
}
