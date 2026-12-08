<?php

declare(strict_types=1);

namespace Plumber\Http\Exception;

use Plumber\Http\Enum\Status;
use RuntimeException;
use Throwable;

/**
 * An error the client should see with its status code. Anything else renders as a 500. Without a message, the
 * status code's reason phrase is the message ("Error" for a code {@see Status} does not know).
 */
final class HttpException extends RuntimeException
{
    /**
     * @param int<400, 599> $status
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly int $status,
        string $message = '',
        public readonly array $headers = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct(
            $message !== '' ? $message : Status::tryFrom($status)?->reasonPhrase() ?? 'Error',
            $status,
            $previous,
        );
    }
}
