<?php

declare(strict_types=1);

namespace Plumber\Http\Exception;

use InvalidArgumentException;
use Plumber\Http\Enum\Status;
use RuntimeException;
use Throwable;

use function sprintf;

/**
 * An error the client should see with its status code, a 4xx or 5xx. Anything else renders as a 500. Without a
 * message, the status code's reason phrase is the message ("Error" for a code {@see Status} does not know).
 */
final class HttpException extends RuntimeException
{
    /** @var int<400, 599> */
    public readonly int $status;

    /**
     * @param Status|int<400, 599> $status a case (`Status::NotFound`) or the code itself
     * @param array<string, string> $headers
     *
     * @throws InvalidArgumentException for a status outside 400-599
     */
    public function __construct(
        Status|int $status,
        string $message = '',
        public readonly array $headers = [],
        ?Throwable $previous = null,
    ) {
        $code = $status instanceof Status ? $status->value : $status;
        // The range above is for the caller's analyzer: PHP doesn't check it, so this does.
        // @mago-expect analysis:docblock-type-contradiction,redundant-condition-given-docblock-type(2)
        if ($code < 400 || $code > 599) {
            throw new InvalidArgumentException(sprintf('An HttpException takes a 4xx or 5xx status, got %d.', $code));
        }

        $this->status = $code;

        parent::__construct(
            $message !== '' ? $message : Status::tryFrom($this->status)?->reasonPhrase() ?? 'Error',
            $this->status,
            $previous,
        );
    }
}
