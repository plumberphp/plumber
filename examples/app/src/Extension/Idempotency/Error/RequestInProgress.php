<?php

declare(strict_types=1);

namespace App\Extension\Idempotency\Error;

/**
 * The request that claimed the Idempotency-Key has not answered yet.
 */
final readonly class RequestInProgress {}
