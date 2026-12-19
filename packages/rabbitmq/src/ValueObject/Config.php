<?php

declare(strict_types=1);

namespace Plumber\RabbitMq\ValueObject;

use InvalidArgumentException;

/**
 * Where the broker is and how to log in. The password is kept in a SensitiveParameterValue, read through
 * password(): dumping, exporting or logging a Config never shows it, and serializing one throws.
 */
final readonly class Config
{
    public const int DEFAULT_PORT = 5_672;

    public const int TLS_PORT = 5_671;

    private \SensitiveParameterValue $password;

    public function __construct(
        public string $host,
        public string $user,
        #[\SensitiveParameter]
        string $password,
        public int $port = self::DEFAULT_PORT,
        public string $vhost = '/',
        public bool $tls = false,
        public int $heartbeat = 0,
    ) {
        $this->password = new \SensitiveParameterValue($password);
    }

    /**
     * @param string $dsn amqp://user:password@host:5672/vhost?heartbeat=30 (the vhost is optional, percent-encoded);
     *                    amqps:// connects over TLS (port 5671). heartbeat is in seconds, 0 (the default) is off: turn
     *                    it on to keep an idle connection alive through a proxy, but a job running longer than twice
     *                    the interval then loses the connection, because nothing sends heartbeats while it runs.
     *
     * @throws InvalidArgumentException when the string is not an amqp:// or amqps:// URL.
     */
    public static function fromDsn(#[\SensitiveParameter] string $dsn): self
    {
        $parts = parse_url($dsn);
        $scheme = $parts['scheme'] ?? '';
        if ($parts === false || !in_array($scheme, ['amqp', 'amqps'], true) || !isset($parts['host'])) {
            throw new InvalidArgumentException('Not an amqp:// or amqps:// DSN.');
        }

        $tls = $scheme === 'amqps';
        $query = [];
        parse_str($parts['query'] ?? '', $query);
        $heartbeat = is_string($query['heartbeat'] ?? null) ? max(0, (int) $query['heartbeat']) : 0;

        $vhost = isset($parts['path']) && $parts['path'] !== '/' ? rawurldecode(substr($parts['path'], 1)) : '/';

        return new self(
            $parts['host'],
            rawurldecode($parts['user'] ?? 'guest'),
            rawurldecode($parts['pass'] ?? 'guest'),
            $parts['port'] ?? ($tls ? self::TLS_PORT : self::DEFAULT_PORT),
            $vhost,
            $tls,
            $heartbeat,
        );
    }

    public function password(): string
    {
        return (string) $this->password->getValue();
    }
}
