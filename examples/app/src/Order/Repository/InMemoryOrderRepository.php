<?php

declare(strict_types=1);

namespace App\Order\Repository;

use App\Order\Contract\OrderRepositoryInterface;
use App\Order\Entity\Order;
use App\Order\Enum\Marketplace;
use Override;

/** Orders live in the worker: fine for a quick try and the tests, not across processes (the queue worker is one). */
final class InMemoryOrderRepository implements OrderRepositoryInterface
{
    /** @var array<string, Order> */
    private array $orders = [];

    #[Override]
    public function receive(Order $order): bool
    {
        $key = self::key($order->marketplace, $order->externalId);
        if (isset($this->orders[$key])) {
            return false;
        }

        $this->orders[$key] = $order;

        return true;
    }

    #[Override]
    public function save(Order $order): void
    {
        $this->orders[self::key($order->marketplace, $order->externalId)] = $order;
    }

    #[Override]
    public function find(Marketplace $marketplace, string $externalId): ?Order
    {
        return $this->orders[self::key($marketplace, $externalId)] ?? null;
    }

    private static function key(Marketplace $marketplace, string $externalId): string
    {
        return "{$marketplace->value}:{$externalId}";
    }
}
