<?php

declare(strict_types=1);

namespace App\Order\Enum;

use InvalidArgumentException;

/**
 * The marketplaces that call the order webhook. Each spells an order differently; normalize() is the only place
 * that knows how, so the rest of the flow sees [externalId, total].
 */
enum Marketplace: string
{
    case Temu = 'temu';
    case Kaufland = 'kaufland';
    case WooCommerce = 'woocommerce';

    /**
     * @param array<string, mixed> $raw
     *
     * @return array{externalId: string, total: float}
     *
     * @throws InvalidArgumentException when a field the marketplace always sends is missing.
     */
    public function normalize(array $raw): array
    {
        [$id, $total] = match ($this) {
            self::Temu => ['parent_order_sn', 'amount'],
            self::Kaufland => ['id_order', 'price_cents'],
            self::WooCommerce => ['id', 'total'],
        };
        is_string($raw[$id] ?? null)
            || is_int($raw[$id] ?? null)
            || throw new InvalidArgumentException("{$this->value} order: {$id} is missing.");
        is_scalar($raw[$total] ?? null)
            || throw new InvalidArgumentException("{$this->value} order: {$total} is missing.");

        $amount = $raw[$total];
        is_numeric($amount) || throw new InvalidArgumentException("{$this->value} order: {$total} is not a number.");

        $value = $this === self::Kaufland ? (int) $amount / 100 : (float) $amount;
        is_finite($value) && $value >= 0
            || throw new InvalidArgumentException("{$this->value} order: {$total} is out of range.");

        return ['externalId' => (string) $raw[$id], 'total' => $value];
    }
}
