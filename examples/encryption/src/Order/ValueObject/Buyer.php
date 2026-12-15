<?php

declare(strict_types=1);

namespace Marketplace\Order\ValueObject;

use JsonSerializable;
use Marketplace\Order\Error\InvalidOrder;
use Plumber\Result\Result;

use function Plumber\{Result\err, Result\ok};

/** The personal data of an order: stored only encrypted, as one JSON document. */
final readonly class Buyer implements JsonSerializable
{
    /**
     * @param array<array-key, string> $address
     */
    public function __construct(
        public string $name,
        public string $email,
        public string $phone,
        public array $address,
    ) {}

    /**
     * The buyer and shipping_address objects of a Temu order (NewOrder::fromTemu()).
     *
     * @return Result<self, InvalidOrder>
     */
    public static function fromTemu(mixed $buyer, mixed $address): Result
    {
        $buyer = is_array($buyer) ? $buyer : [];
        $name = self::text($buyer['name'] ?? null, 200);
        $email = filter_var($buyer['email'] ?? null, FILTER_VALIDATE_EMAIL);
        $phone = self::text($buyer['phone'] ?? null, 32);
        $given = is_array($address) ? $address : [];
        $lines = array_filter(
            array_map(static fn(mixed $line): ?string => self::text($line, 200), $given),
            static fn(?string $line): bool => $line !== null, // not the default filter: it would drop "0"
        );
        $validAddress = $lines !== [] && count($lines) === count($given);

        $errors = array_filter([
            'buyer.name' => $name === null ? 'A string of 1 to 200 characters.' : null,
            'buyer.email' => is_string($email) ? null : 'An email address.',
            'buyer.phone' => $phone === null ? 'A string of 1 to 32 characters.' : null,
            'shipping_address' => $validAddress ? null : 'Strings of 1 to 200 characters, e.g. {"city": "…"}.',
        ]);
        if ($errors !== [] || $name === null || !is_string($email) || $phone === null || !$validAddress) {
            return err(new InvalidOrder($errors));
        }

        return ok(new self($name, $email, $phone, $lines));
    }

    /** A trimmed string of 1 to $max characters, or null. */
    public static function text(mixed $value, int $max): ?string
    {
        $text = is_string($value) ? trim($value) : '';

        return $text === '' || mb_strlen($text) > $max ? null : $text;
    }

    /** The form the blind index hashes, so that `Ada@Example.com` finds `ada@example.com`. */
    public static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /**
     * @param array{name: string, email: string, phone: string, address: array<array-key, string>} $data
     */
    public static function fromArray(array $data): self
    {
        return new self($data['name'], $data['email'], $data['phone'], $data['address']);
    }

    /**
     * @return array{name: string, email: string, phone: string, address: array<array-key, string>}
     */
    #[\Override]
    public function jsonSerialize(): array
    {
        return ['name' => $this->name, 'email' => $this->email, 'phone' => $this->phone, 'address' => $this->address];
    }
}
