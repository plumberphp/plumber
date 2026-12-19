<?php

declare(strict_types=1);

namespace App\Extension\Webhooks\Store;

use App\Extension\Webhooks\Contract\SeenSetInterface as SeenSet;
use Override;
use Predis\ClientInterface as Redis;

/**
 * The ids in Redis, shared by every worker and container: SET NX is the duplicate check, so of two deliveries racing
 * each other exactly one is handled, and the key expires on its own after KEEP_SECONDS (Redis's clock, not $now).
 */
final readonly class RedisSeenSet implements SeenSet
{
    /** SET option: expire after the seconds that follow. */
    private const string EXPIRE = 'EX';

    /** SET option: write only if the key does not exist. */
    private const string ONLY_IF_ABSENT = 'NX';

    public function __construct(
        private Redis $redis,
        private string $prefix = 'example:webhook:',
    ) {}

    #[Override]
    public function add(string $id, int $now): bool
    {
        return (
            $this->redis->set(
                "{$this->prefix}{$id}",
                (string) $now,
                self::EXPIRE,
                self::KEEP_SECONDS,
                self::ONLY_IF_ABSENT,
            ) !== null
        );
    }

    #[Override]
    public function forget(string $id): void
    {
        $this->redis->del(["{$this->prefix}{$id}"]);
    }
}
