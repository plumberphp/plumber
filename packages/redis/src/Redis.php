<?php

declare(strict_types=1);

namespace Plumber\Redis;

use InvalidArgumentException;
use Override;
use Plumber\App;
use Plumber\Container\Container;
use Plumber\Contract\ExtensionInterface;
use Plumber\ValueObject\RetryPolicy;
use Predis\Client;
use Predis\ClientInterface;
use Predis\Connection\Parameters;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;

/**
 * Redis for an app. register() binds, unless the id is already bound, Predis's ClientInterface, the PSR-16
 * CacheInterface (Cache, keys under `<prefix>cache:`) and Queue (keys under `<prefix>queue:`): bind your own before
 * extend() to replace one. Predis connects on the first command, so a FrankenPHP worker boots without Redis; in a
 * worker, register Middleware\ResetConnection, since one connection serves every request. The client is yours too,
 * for anything else Redis does: counters, locks, rate limits, a key-value store.
 *
 * ```php
 * $app->extend(new Redis('redis://redis:6379/0'));
 * ```
 */
final readonly class Redis implements ExtensionInterface
{
    /** A DSN may carry the password: dumping or serializing the extension never shows it. */
    private \SensitiveParameterValue $dsn;

    /**
     * @param string $dsn redis://[:password@]host[:port][/database] (rediss:// for TLS)
     * @param RetryPolicy $retry how the queue retries a job that throws: `new RetryPolicy(maxAttempts: 5)`
     * @param string $prefix of every key the cache and the queue write: two apps sharing a database need two
     *
     * @throws InvalidArgumentException when the DSN asks for a persistent connection.
     */
    public function __construct(
        #[\SensitiveParameter]
        string $dsn = 'redis://127.0.0.1:6379/0',
        private RetryPolicy $retry = new RetryPolicy(),
        private string $prefix = 'plumber:',
    ) {
        if (self::persistent($dsn)) {
            throw new InvalidArgumentException(
                'A persistent Redis connection outlives the request, and so does what a request that died left on it '
                . '(an open MULTI, a WATCH): remove `persistent` from the DSN.',
            );
        }

        $this->dsn = new \SensitiveParameterValue($dsn);
    }

    #[Override]
    public function register(App $app): void
    {
        $app->container->fallback([
            ClientInterface::class => fn(): ClientInterface => new Client((string) $this->dsn->getValue()),
            CacheInterface::class => fn(Container $c): Cache => new Cache(
                $c->make(ClientInterface::class),
                "{$this->prefix}cache:",
            ),
            Queue::class => fn(Container $c): Queue => new Queue(
                $c->make(ClientInterface::class),
                $c,
                $c->make(LoggerInterface::class),
                $this->retry,
                "{$this->prefix}queue:",
            ),
        ]);
    }

    /**
     * Read as Predis reads it: its own parser, then its socket factory's test, under which an id (`persistent=pool`)
     * is persistent too.
     */
    private static function persistent(#[\SensitiveParameter] string $dsn): bool
    {
        try {
            // Predis types it string, but it reads null when the DSN doesn't set it.
            // @mago-expect analysis:redundant-condition-given-docblock-type
            $persistent = Parameters::create($dsn)->persistent ?? false;
        } catch (InvalidArgumentException) {
            return false; // a DSN Predis can't parse fails when the client is built, as it always has
        }

        return filter_var($persistent, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== false;
    }
}
