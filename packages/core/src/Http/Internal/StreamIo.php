<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Http\Internal;

use Closure;
use RuntimeException;

use function restore_error_handler;
use function set_error_handler;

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
}
