<?php

declare(strict_types=1);

namespace Marketplace\Order\ValueObject;

use JsonSerializable;

/** A stored order, its buyer decrypted. */
final readonly class Order implements JsonSerializable
{
    public function __construct(
        public int $id,
        public string $marketplace,
        public string $externalId,
        public int $totalMinor,
        public string $currency,
        public Buyer $buyer,
    ) {}

    /**
     * @return array{id: int, marketplace: string, external_id: string, total_minor: int, currency: string, buyer: Buyer}
     */
    #[\Override]
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'marketplace' => $this->marketplace,
            'external_id' => $this->externalId,
            'total_minor' => $this->totalMinor,
            'currency' => $this->currency,
            'buyer' => $this->buyer,
        ];
    }
}
