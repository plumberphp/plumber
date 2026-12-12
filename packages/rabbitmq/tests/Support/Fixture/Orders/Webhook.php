<?php

declare(strict_types=1);

namespace Plumber\RabbitMq\Tests\Support\Fixture\Orders;

use Plumber\RabbitMq\Jobs;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Stage 1, the HTTP request: authenticate, queue the raw payload, answer 202. Nothing else happens here, so a slow
 * database or a retry storm from the marketplace never turns into webhook timeouts.
 */
final readonly class Webhook
{
    public function __construct(
        private Jobs $jobs,
    ) {}

    /** @return array{queued: string} */
    public function __invoke(Request $request, string $marketplace): array
    {
        $raw = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);

        return ['queued' => $this->jobs->dispatch(
            IntakeOrder::class,
            ['marketplace' => Marketplace::from($marketplace)->value, 'raw' => $raw],
            'orders.intake',
        )];
    }
}
