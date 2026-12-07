<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Http\Exception;

use RuntimeException;
use Throwable;

/**
 * An error the client should see with its status code. Anything else renders as a 500.
 */
final class HttpException extends RuntimeException
{
    private const array REASONS = [
        400 => 'Bad Request',
        401 => 'Unauthorized',
        403 => 'Forbidden',
        404 => 'Not Found',
        405 => 'Method Not Allowed',
        409 => 'Conflict',
        413 => 'Content Too Large',
        415 => 'Unsupported Media Type',
        422 => 'Unprocessable Content',
        429 => 'Too Many Requests',
        500 => 'Internal Server Error',
        501 => 'Not Implemented',
        503 => 'Service Unavailable',
    ];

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
        parent::__construct($message !== '' ? $message : self::REASONS[$status] ?? 'Error', $status, $previous);
    }
}
