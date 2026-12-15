<?php

declare(strict_types=1);

namespace Marketplace\Order\ValueObject;

use Marketplace\Order\Error\InvalidOrder;
use Plumber\Result\Result;

use function Plumber\Result\err;

/** An order as it arrives from a marketplace, before it is stored. */
final readonly class NewOrder
{
    public function __construct(
        public string $marketplace,
        public string $externalId,
        public int $totalMinor,
        public string $currency,
        public Buyer $buyer,
    ) {}

    /**
     * A Temu order, in a simplified shape of this example's own (not Temu's API schema):
     * `{"order_sn": "…", "total": 2599, "currency": "EUR", "buyer": {"name": "…", "email": "…", "phone": "…"},
     * "shipping_address": {"line1": "…", "city": "…", "postcode": "…", "country": "HU"}}`, total in minor units.
     *
     * @return Result<self, InvalidOrder>
     */
    public static function fromTemu(mixed $body): Result
    {
        $body = is_array($body) ? $body : [];
        $sn = Buyer::text($body['order_sn'] ?? null, 64);
        $total = filter_var($body['total'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $currency = filter_var($body['currency'] ?? null, FILTER_VALIDATE_REGEXP, [
            'options' => ['regexp' => '/^[A-Z]{3}$/'],
        ]);
        $buyer = Buyer::fromTemu($body['buyer'] ?? null, $body['shipping_address'] ?? null);

        $errors =
            array_filter([
                'order_sn' => $sn === null ? 'A string of 1 to 64 characters.' : null,
                'total' => is_int($total) ? null : 'A whole number of minor units, 0 or more.',
                'currency' => is_string($currency) ? null : 'An ISO 4217 code, e.g. EUR.',
            ]) + ($buyer->isErr() ? $buyer->unwrapErr()->errors : []);
        if ($errors !== [] || $sn === null || !is_int($total) || !is_string($currency)) {
            return err(new InvalidOrder($errors));
        }

        return $buyer->map(static fn(Buyer $buyer): self => new self('temu', $sn, $total, $currency, $buyer));
    }
}
