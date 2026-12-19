<?php

declare(strict_types=1);

namespace App\Extension\Idempotency\Store;

use App\Extension\Idempotency\Contract\IdempotencyStoreInterface as IdempotencyStore;
use App\Extension\Idempotency\Error\{KeyReused, RequestInProgress};
use App\Extension\Idempotency\ValueObject\StoredResponse;
use Countable;
use Plumber\Result\Result;

use function Plumber\{Result\err, Result\ok};

/**
 * One worker's keys, for tests and USER_STORAGE=memory. Workers don't share them: use PdoIdempotencyStore when more
 * than one serves the API. Keys are dropped once they are KEEP_SECONDS old.
 */
final class InMemoryIdempotencyStore implements IdempotencyStore, Countable
{
    /** @var array<string, array{fingerprint: string, claimedAt: int, response: ?StoredResponse}> oldest claim first */
    private array $keys = [];

    #[\Override]
    #[\NoDiscard]
    public function claim(string $principal, string $key, string $fingerprint, int $now): Result
    {
        foreach ($this->keys as $old => $oldest) {
            if ($oldest['claimedAt'] > ($now - self::KEEP_SECONDS)) {
                break; // the rest were claimed later
            }

            unset($this->keys[$old]);
        }

        $id = "{$principal}\0{$key}";
        $claim = $this->keys[$id] ?? null;

        if (
            $claim === null
            || $claim['claimedAt'] <= ($now - self::KEEP_SECONDS) // left by a clock that went back
            || $claim['response'] === null && $claim['claimedAt'] <= ($now - self::LEASE_SECONDS)
        ) {
            unset($this->keys[$id]); // claimed anew: it goes to the end, with the latest claims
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

    /** The keys it holds. */
    #[\Override]
    public function count(): int
    {
        return count($this->keys);
    }
}
