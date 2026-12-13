<?php

declare(strict_types=1);

namespace App\Extension\Idempotency\Store;

use App\Extension\Idempotency\Contract\IdempotencyStoreInterface;
use App\Extension\Idempotency\Error\KeyReused;
use App\Extension\Idempotency\Error\RequestInProgress;
use App\Extension\Idempotency\ValueObject\StoredResponse;
use Plumber\Result\Result;

use function Plumber\Result\err;
use function Plumber\Result\ok;

/**
 * One worker's keys, for tests and USER_STORAGE=memory. Workers don't share them: use PdoIdempotencyStore when more
 * than one serves the API.
 */
final class InMemoryIdempotencyStore implements IdempotencyStoreInterface
{
    /** @var array<string, array{fingerprint: string, claimedAt: int, response: ?StoredResponse}> */
    private array $keys = [];

    #[\Override]
    #[\NoDiscard]
    public function claim(string $principal, string $key, string $fingerprint, int $now): Result
    {
        $id = "{$principal}\0{$key}";
        $claim = $this->keys[$id] ?? null;

        if (
            $claim === null
            || $claim['claimedAt'] <= ($now - self::KEEP_SECONDS)
            || $claim['response'] === null && $claim['claimedAt'] <= ($now - self::LEASE_SECONDS)
        ) {
            $this->keys[$id] = ['fingerprint' => $fingerprint, 'claimedAt' => $now, 'response' => null];

            return ok(null);
        }

        return match (true) {
            $claim['fingerprint'] !== $fingerprint => err(new KeyReused()),
            $claim['response'] === null => err(new RequestInProgress()),
            default => ok($claim['response']),
        };
    }

    #[\Override]
    public function complete(string $principal, string $key, StoredResponse $response): void
    {
        $id = "{$principal}\0{$key}";
        if (array_key_exists($id, $this->keys)) {
            $this->keys[$id]['response'] = $response;
        }
    }

    #[\Override]
    public function release(string $principal, string $key): void
    {
        unset($this->keys["{$principal}\0{$key}"]);
    }
}
