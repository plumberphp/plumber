<?php

declare(strict_types=1);

namespace Plumber\Http\Internal;

use Closure;
use Plumber\Http\Enum\FileMode;
use Plumber\Http\Enum\PhpStream;
use RuntimeException;

use function fopen;
use function fwrite;
use function restore_error_handler;
use function rewind;
use function set_error_handler;
use function strlen;

/**
 * @internal
 */
final class StreamIo
{
    /**
     * Runs a stream function, turning its warnings and a `false` result into a RuntimeException.
     *
     * @template T
     *
     * @param Closure(): (T|false) $operation
     *
     * @return T
     *
     * @throws RuntimeException
     */
    public static function attempt(Closure $operation, string $message): mixed
    {
        set_error_handler(
            static fn(int $severity, string $error): never => throw new RuntimeException($message . ' ' . $error),
        );

        try {
            $result = $operation();
        } finally {
            restore_error_handler();
        }

        return $result === false ? throw new RuntimeException($message) : $result;
    }

    /**
     * Opens a php://temp stream holding $content, positioned at its start.
     *
     * @return resource
     *
     * @throws RuntimeException
     */
    public static function temp(string $content = '')
    {
        $resource = fopen(filename: PhpStream::Temp->value, mode: FileMode::ReadWrite->value);
        if ($resource === false || fwrite($resource, $content) !== strlen($content) || !rewind($resource)) {
            throw new RuntimeException('Cannot open a temporary stream.');
        }

        return $resource;
    }
}
