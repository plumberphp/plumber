<?php

declare(strict_types=1);

namespace App\Order\Repository;

use App\{
    Order\Contract\OrderRepositoryInterface as OrderRepository,
    Order\Entity\Order,
    Order\Enum\Marketplace,
    Order\Enum\OrderStatus
};
use Override;
use Predis\ClientInterface as Redis;

/**
 * Orders in Redis, shared by the web workers and the queue worker. SET NX is the duplicate check: of two webhook
 * retries racing each other, exactly one wins. Redis is not a system of record: a real shop writes the order to its
 * database here, and keeps the NX key (or a UNIQUE index) for the check.
 */
final readonly class RedisOrderRepository implements OrderRepository
{
    /** SET option: expire after the seconds that follow. */
    private const string EXPIRE = 'EX';

    /** SET option: write only if the key does not exist. */
    private const string ONLY_IF_ABSENT = 'NX';

    /** Longer than any marketplace retries a webhook for: the key is what de-duplicates them. */
    private const int TTL_SECONDS = 2_592_000;

    public function __construct(
        private Redis $redis,
        private string $prefix = 'example:order:',
    ) {}

    #[Override]
    public function receive(Order $order): bool
    {
        return (
            $this->redis->set(
                $this->key($order->marketplace, $order->externalId),
                $this->encode($order),
                self::EXPIRE,
                self::TTL_SECONDS,
                self::ONLY_IF_ABSENT,
            ) !== null
        );
    }

    #[Override]
    public function save(Order $order): void
    {
        $this->redis->set(
            $this->key($order->marketplace, $order->externalId),
            $this->encode($order),
            self::EXPIRE,
            self::TTL_SECONDS,
        );
    }

    #[Override]
    public function find(Marketplace $marketplace, string $externalId): ?Order
    {
        $json = $this->redis->get($this->key($marketplace, $externalId));
        if (!is_string($json)) {
            return null;
        }

        /** @var array{total: float, status: string} $data */
        $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        return new Order($marketplace, $externalId, $data['total'], OrderStatus::from($data['status']));
    }

    private function key(Marketplace $marketplace, string $externalId): string
    {
        return "{$this->prefix}{$marketplace->value}:{$externalId}";
    }

    private function encode(Order $order): string
    {
        return json_encode(['total' => $order->total, 'status' => $order->status->value], JSON_THROW_ON_ERROR);
    }
}
