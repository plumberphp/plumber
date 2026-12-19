<?php

declare(strict_types=1);

namespace App\Extension\Webhooks;

use App\Extension\Webhooks\Contract\WebhookTransportInterface as WebhookTransport;
use App\Extension\Webhooks\Error\DeliveryFailed;
use App\Extension\Webhooks\ValueObject\WebhookSecret;
use DateTimeImmutable;
use DateTimeInterface as DateTime;
use Plumber\Result\Result;

/**
 * Sends events to one receiver as Standard Webhooks messages: {"type", "timestamp", "data"}, with webhook-id
 * (the receiver's key to drop a duplicate), webhook-timestamp and webhook-signature.
 */
final readonly class WebhookSender
{
    public function __construct(
        #[\SensitiveParameter]
        private WebhookSecret $secret,
        private WebhookTransport $transport,
        private string $url,
    ) {}

    // #region send
    /**
     * @param array<string, mixed> $data
     *
     * @return Result<null, DeliveryFailed>
     */
    #[\NoDiscard]
    public function send(string $type, array $data, DateTimeImmutable $now): Result
    {
        $id = 'msg_' . bin2hex(random_bytes(12));
        $body = json_encode([
            'type' => $type,
            'timestamp' => $now->format(DateTime::RFC3339),
            'data' => $data,
        ], JSON_THROW_ON_ERROR);

        return $this->transport->post(
            $this->url,
            [
                'Content-Type' => 'application/json',
                'webhook-id' => $id,
                'webhook-timestamp' => (string) $now->getTimestamp(),
                'webhook-signature' => $this->secret->sign($id, $now->getTimestamp(), $body),
            ],
            $body,
        );
    }

    // #endregion send
}
