<?php

declare(strict_types=1);

namespace Plumber\Tests\Support;

use function stream_wrapper_register;
use function stream_wrapper_unregister;
use function in_array;
use function stream_get_wrappers;

/**
 * A stream wrapper whose reads, writes and stat all fail, for the error paths of a Stream.
 */
final class FailingStreamWrapper
{
    public const string PROTOCOL = 'plumber-failing';

    /** @var resource|null set by PHP */
    public $context;

    /**
     * @return resource opened on the failing wrapper, which is registered for the call only
     */
    public static function open(string $mode = 'r+')
    {
        stream_wrapper_register(self::PROTOCOL, self::class);

        try {
            return fopen(self::PROTOCOL . '://stream', $mode) ?: throw new \RuntimeException('Cannot open the failing stream.');
        } finally {
            in_array(self::PROTOCOL, stream_get_wrappers(), strict: true) && stream_wrapper_unregister(self::PROTOCOL);
        }
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_write(string $data): int|false
    {
        return false;
    }

    public function stream_read(int $count): string|false
    {
        return false;
    }

    /**
     * @return array<string, int>|false
     */
    public function stream_stat(): array|false
    {
        return false;
    }

    public function stream_eof(): bool
    {
        return true;
    }
}
