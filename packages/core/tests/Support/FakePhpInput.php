<?php

declare(strict_types=1);

namespace Plumber\Tests\Support;

use Plumber\Http\Enum\PhpStream;

use function stream_wrapper_register;
use function stream_wrapper_restore;
use function stream_wrapper_unregister;

/**
 * Stands in for the `php` stream wrapper so that php://input serves a body, which the CLI never has.
 */
final class FakePhpInput
{
    /** The body php://input serves. */
    public static string $body = '';

    /** @var list<int> the length asked of every read of the stream */
    public static array $reads = [];

    /** How many times php://input was opened. */
    public static int $opens = 0;

    /** @var resource|null set by PHP */
    public $context;

    private int $position = 0;

    /**
     * Runs $work with php://input serving $body, then puts the real wrapper back.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public static function serve(string $body, callable $work): mixed
    {
        self::$body = $body;
        self::$reads = [];
        self::$opens = 0;
        stream_wrapper_unregister('php');
        stream_wrapper_register('php', self::class);

        try {
            return $work();
        } finally {
            stream_wrapper_unregister('php');
            stream_wrapper_restore('php');
        }
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        ++self::$opens;

        return $path === PhpStream::Input->value;
    }

    public function stream_read(int $count): string
    {
        self::$reads[] = $count;
        $chunk = substr(self::$body, $this->position, $count);
        $this->position += strlen($chunk);

        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->position >= strlen(self::$body);
    }

    public function stream_seek(int $offset, int $whence): bool
    {
        if ($whence !== SEEK_SET) {
            return false;
        }

        $this->position = $offset;

        return true;
    }

    public function stream_tell(): int
    {
        return $this->position;
    }

    /** @return array<string, int> */
    public function stream_stat(): array
    {
        return ['size' => strlen(self::$body)];
    }
}
