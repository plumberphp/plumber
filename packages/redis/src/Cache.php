<?php

declare(strict_types=1);

namespace Plumber\Redis;

use DateInterval;
use DateTimeImmutable;
use JsonException;
use Override;
use Plumber\Redis\Exception\InvalidKey;
use Predis\ClientInterface;
use Psr\SimpleCache\CacheInterface;

/**
 * PSR-16 over Redis. Values are stored as JSON, so a cache holds null, scalars and arrays (an object comes back as
 * an array, or as what its JsonSerializable returned): nothing is ever unserialize()d from Redis. Every key lives
 * under `$prefix`, and clear() removes only those, never the rest of the database.
 */
final readonly class Cache implements CacheInterface
{
    public function __construct(
        private ClientInterface $redis,
        private string $prefix = 'plumber:cache:',
    ) {}

    #[Override]
    public function get(string $key, mixed $default = null): mixed
    {
        $raw = $this->redis->get($this->key($key));

        return is_string($raw) ? self::decode($raw, $default) : $default;
    }

    #[Override]
    public function set(string $key, mixed $value, int|DateInterval|null $ttl = null): bool
    {
        $key = $this->key($key);
        try {
            $json = json_encode($value, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidKey('Only JSON-encodable values can be cached: ' . $e->getMessage(), previous: $e);
        }

        $seconds = self::seconds($ttl);
        if ($seconds !== null && $seconds <= 0) {
            // PSR-16: an expired TTL deletes the entry.
            $this->redis->del([$key]);

            return true;
        }

        $seconds === null ? $this->redis->set($key, $json) : $this->redis->setex($key, $seconds, $json);

        return true;
    }

    #[Override]
    public function delete(string $key): bool
    {
        $this->redis->del([$this->key($key)]);

        return true;
    }

    #[Override]
    public function clear(): bool
    {
        $cursor = '0';
        do {
            /** @var array{string, list<string>} $page */
            $page = $this->redis->scan($cursor, [
                'MATCH' => addcslashes($this->prefix, '*?[]\\') . '*',
                'COUNT' => 500,
            ]);
            [$cursor, $keys] = $page;
            if ($keys !== []) {
                $this->redis->unlink($keys);
            }
        } while ($cursor !== '0');

        return true;
    }

    /**
     * A value another writer left unreadable is a miss, not a JsonException the PSR-16 caller does not expect.
     */
    private static function decode(string $raw, mixed $default): mixed
    {
        try {
            return json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $default;
        }
    }

    /**
     * The result is an array, so a key like "42" comes back as the integer 42: PHP turns numeric-string keys into
     * integers.
     */
    #[Override]
    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $keys = self::strings($keys);
        /** @var list<?string> $values */
        $values = $keys === [] ? [] : $this->redis->mget(array_map($this->key(...), $keys));
        $found = [];
        foreach ($keys as $i => $key) {
            $found[$key] = is_string($values[$i]) ? self::decode($values[$i], $default) : $default;
        }

        return $found;
    }

    #[Override]
    public function setMultiple(iterable $values, int|DateInterval|null $ttl = null): bool
    {
        // @mago-expect analysis:mixed-assignment
        // @mago-expect analysis:mixed-assignment
        foreach ($values as $key => $value) {
            $this->set((string) $key, $value, $ttl);
        }

        return true;
    }

    #[Override]
    public function deleteMultiple(iterable $keys): bool
    {
        $keys = array_map($this->key(...), self::strings($keys));
        if ($keys !== []) {
            $this->redis->del($keys);
        }

        return true;
    }

    #[Override]
    public function has(string $key): bool
    {
        return $this->redis->exists($this->key($key)) === 1;
    }

    /**
     * @param iterable<mixed> $keys
     *
     * @return list<string>
     */
    private static function strings(iterable $keys): array
    {
        $strings = [];
        // @mago-expect analysis:mixed-assignment
        foreach ($keys as $key) {
            $strings[] = is_string($key) ? $key : throw new InvalidKey('A cache key is a string.');
        }

        return $strings;
    }

    private function key(string $key): string
    {
        if ($key === '' || strpbrk($key, '{}()/\@:') !== false) {
            throw new InvalidKey('A cache key is not empty and has none of {}()/\@:');
        }

        return $this->prefix . $key;
    }

    private static function seconds(int|DateInterval|null $ttl): ?int
    {
        if ($ttl instanceof DateInterval) {
            $now = new DateTimeImmutable();

            return $now->add($ttl)->getTimestamp() - $now->getTimestamp();
        }

        return $ttl;
    }
}
