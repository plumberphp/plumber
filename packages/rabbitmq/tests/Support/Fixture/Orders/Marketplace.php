<?php

declare(strict_types=1);

namespace Plumber\RabbitMq\Tests\Support\Fixture\Orders;

enum Marketplace: string
{
    case Temu = 'temu';
    case Kaufland = 'kaufland';
    case WooCommerce = 'woocommerce';

    /**
     * Each marketplace spells an order differently; the rest of the flow only sees [externalId, total].
     *
     * @param array<string, mixed> $raw
     *
     * @return array{externalId: string, total: float}
     */
    public function normalize(array $raw): array
    {
        return match ($this) {
            self::Temu => ['externalId' => (string) $raw['parent_order_sn'], 'total' => (float) $raw['amount']],
            self::Kaufland => ['externalId' => (string) $raw['id_order'], 'total' => $raw['price_cents'] / 100],
            self::WooCommerce => ['externalId' => (string) $raw['id'], 'total' => (float) $raw['total']],
        };
    }
}
