<?php

declare(strict_types=1);

namespace Plumber\RabbitMq\Tests\Support\Fixture\Orders;

/** Stands in for the orders table: a UNIQUE (marketplace, external_id) key is what makes intake idempotent. */
final class OrderStore
{
    /** @var array<string, array{externalId: string, total: float}> */
    public array $received = [];

    /** @var list<string> */
    public array $accepted = [];

    public int $duplicates = 0;

    /** @param array{externalId: string, total: float} $order */
    public function receive(Marketplace $marketplace, array $order): bool
    {
        $key = "{$marketplace->value}:{$order['externalId']}";
        if (isset($this->received[$key])) {
            ++$this->duplicates;

            return false;
        }

        $this->received[$key] = $order;

        return true;
    }
}
