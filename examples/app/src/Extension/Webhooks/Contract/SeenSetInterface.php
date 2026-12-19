<?php

declare(strict_types=1);

namespace App\Extension\Webhooks\Contract;

/**
 * The webhook-ids of the messages handled lately. A sender's retry keeps the id of the message it retries (signed
 * again, with a new timestamp), and so does a replay of a captured delivery: both are recognised by the id alone.
 */
interface SeenSetInterface
{
    /**
     * Four days: a Standard Webhooks sender retries for "multiple days", and the spec's example schedule makes its
     * last attempt just over three days after the first.
     */
    public const int KEEP_SECONDS = 345_600;

    /**
     * Records the id as seen at $now (a Unix time). False when it was recorded already, less than KEEP_SECONDS ago.
     */
    public function add(string $id, int $now): bool;

    /**
     * Removes the id: its message was not handled after all (the handler failed), and the sender's retry should be.
     */
    public function forget(string $id): void;
}
