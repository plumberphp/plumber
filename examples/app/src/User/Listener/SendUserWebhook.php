<?php

declare(strict_types=1);

namespace App\User\Listener;

use App\Extension\Webhooks\Error\DeliveryFailed;
use App\Extension\Webhooks\WebhookSender;
use App\Shared\Contract\ClockInterface as Clock;
use App\User\Event\UserRegistered;
use DateTimeInterface as DateTime;
use Psr\Log\LoggerInterface as Logger;

/**
 * Tells the WEBHOOK_URL receiver about each new user, as a signed user.registered message. Delivery is in the
 * request, so a failure is logged, never thrown: the user is registered either way. A webhook that must arrive
 * goes through an outbox table and a worker that retries, instead.
 */
final readonly class SendUserWebhook
{
    public function __construct(
        private WebhookSender $sender,
        private Clock $clock,
        private Logger $logger,
    ) {}

    public function __invoke(UserRegistered $event): void
    {
        $user = $event->user;

        $this->sender
            ->send(
                'user.registered',
                [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'createdAt' => $user->createdAt->format(DateTime::ATOM),
                ],
                $this->clock->now(),
            )
            ->unwrapOrElse(fn(
                DeliveryFailed $e,
            ): null => $this->logger->warning('Webhook user.registered for user {id} failed: {reason}', [
                'id' => $user->id,
                'reason' => $e->reason,
            ]));
    }
}
