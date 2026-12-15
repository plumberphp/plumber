<?php

declare(strict_types=1);

namespace Marketplace\Crypto\Exception;

use RuntimeException;

/** A stored value didn't open. Never a business outcome: a key retired too early, or data someone changed. */
final class DecryptionFailed extends RuntimeException
{
    public static function unknownKey(int $keyId): self
    {
        return new self("Key {$keyId} is not in ENCRYPTION_KEYS: add it back until the rotation has moved its rows.");
    }

    public static function tampered(int $keyId): self
    {
        return new self("A value sealed with key {$keyId} failed authentication: changed, moved or truncated.");
    }
}
