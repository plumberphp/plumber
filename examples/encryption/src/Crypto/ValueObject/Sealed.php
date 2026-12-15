<?php

declare(strict_types=1);

namespace Marketplace\Crypto\ValueObject;

/** An encrypted value as it is stored: base64(nonce || ciphertext) and the id of the key that sealed it. */
final readonly class Sealed
{
    public function __construct(
        public int $keyId,
        public string $ciphertext,
    ) {}
}
