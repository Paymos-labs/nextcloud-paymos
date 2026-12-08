<?php

declare(strict_types=1);

namespace OCA\PaymosPayments\Event;

use OCP\EventDispatcher\Event;

/**
 * Dispatched whenever Paymos delivers a cryptographically verified webhook event
 * to Nextcloud (`POST /apps/paymos_payments/webhook`).
 *
 * Other Nextcloud apps can subscribe via IEventDispatcher::addListener() to react
 * to `invoice.paid`, `invoice.paid_over`, `invoice.expired`, `invoice.cancelled`,
 * `withdrawal.completed`, `withdrawal.failed`, and `payment_channel.deposit.*`.
 */
class WebhookReceivedEvent extends Event
{
    /**
     * @param array<string, mixed> $payload Decoded webhook envelope.
     */
    public function __construct(
        private readonly string $eventId,
        private readonly string $eventType,
        private readonly int $version,
        private readonly int $occurredAt,
        private readonly array $payload,
        private readonly string $rawBody
    ) {
        parent::__construct();
    }

    public function getEventId(): string
    {
        return $this->eventId;
    }

    public function getEventType(): string
    {
        return $this->eventType;
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    public function getOccurredAt(): int
    {
        return $this->occurredAt;
    }

    /**
     * @return array<string, mixed>
     */
    public function getPayload(): array
    {
        return $this->payload;
    }

    /**
     * @return array<string, mixed>
     */
    public function getData(): array
    {
        $data = $this->payload['data'] ?? [];

        return is_array($data) ? $data : [];
    }

    public function getRawBody(): string
    {
        return $this->rawBody;
    }
}
