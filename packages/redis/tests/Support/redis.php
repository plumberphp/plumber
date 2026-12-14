<?php

declare(strict_types=1);

use Predis\Client;
use Predis\ClientInterface;

function redisDsn(): string
{
    return getenv('REDIS_URL') ?: 'redis://127.0.0.1:56379/15';
}

/** A client on the test server (compose.services.yaml), or null when none answers: those tests are skipped. */
function redisTestClient(): ?ClientInterface
{
    static $available = null;
    $parts = parse_url(redisDsn());
    $available ??= @fsockopen($parts['host'] ?? '127.0.0.1', $parts['port'] ?? 6_379, timeout: 0.5) !== false;

    return $available ? new Client(redisDsn()) : null;
}
