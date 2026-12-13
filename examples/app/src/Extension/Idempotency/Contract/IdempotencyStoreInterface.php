<?php

declare(strict_types=1);

namespace App\Extension\Idempotency\Contract;

use App\Extension\Idempotency\Error\KeyReused;
use App\Extension\Idempotency\Error\RequestInProgress;
use App\Extension\Idempotency\ValueObject\StoredResponse;
use Plumber\Result\Result;

/**
 * The first response to each Idempotency-Key of each caller. A key is kept for a day, then it is free again.
 */
interface IdempotencyStoreInterface
{
    public const int KEEP_SECONDS = 86_400;

    /**
     * How long a claim may stay unfinished. A request killed between claim() and complete() (fatal error, timeout,
     * restart) never releases its key; past this, a retry takes the key over instead of waiting for KEEP_SECONDS.
     */
    public const int LEASE_SECONDS = 60;

    /**
     * Claims the key, or reports what the request that claimed it first left behind:
     *
     * - Ok(null): the key is new (or expired). Run the request, then complete() or release() it.
     * - Ok(StoredResponse): the same request ran already. Send its response again.
     * - Err(RequestInProgress): the same request is still running.
     * - Err(KeyReused): the key came with another request (another method, path or body).
     *
     * @return Result<?StoredResponse, RequestInProgress|KeyReused>
     */
    #[\NoDiscard]
    public function claim(string $principal, string $key, string $fingerprint, int $now): Result;

    public function complete(string $principal, string $key, StoredResponse $response): void;

    /**
     * Frees a claimed key: the request failed, and a retry with the same key should run it again.
     */
    public function release(string $principal, string $key): void;
}
