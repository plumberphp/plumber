<?php

declare(strict_types=1);

namespace App\Extension\Idempotency\Error;

/**
 * The Idempotency-Key was first sent with another request: a client bug, never retried.
 */
final readonly class KeyReused {}
