<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Http\Message;

use InvalidArgumentException;
use NandorDudas\Plumber\Http\Enum\Status;
use NandorDudas\Plumber\Http\ValueObject\Headers;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

use function preg_match;
use function sprintf;

/**
 * Immutable PSR-7 response.
 */
final readonly class Response extends AbstractMessage implements ResponseInterface
{
    private int $statusCode;

    private string $reasonPhrase;

    /**
     * @param array<array-key, string|list<string>> $headers
     *
     * @throws InvalidArgumentException for a status outside 100-599 or an invalid header, reason or protocol version
     */
    public function __construct(
        Status|int $status = Status::Ok,
        array $headers = [],
        ?StreamInterface $body = null,
        string $reasonPhrase = '',
        string $protocolVersion = '1.1',
    ) {
        $code = $status instanceof Status ? $status->value : $status;

        parent::__construct(Headers::from($headers), $body, $protocolVersion);
        $this->statusCode = self::assertStatus($code);
        $this->reasonPhrase = self::reason($code, $reasonPhrase);
    }

    #[\Override]
    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    /**
     * @throws InvalidArgumentException for a status outside 100-599 or a reason phrase with control characters
     */
    #[\Override]
    #[\NoDiscard]
    public function withStatus(int $code, string $reasonPhrase = ''): static
    {
        return clone($this, [
            'statusCode' => self::assertStatus($code),
            'reasonPhrase' => self::reason($code, $reasonPhrase),
        ]);
    }

    #[\Override]
    public function getReasonPhrase(): string
    {
        return $this->reasonPhrase;
    }

    private static function assertStatus(int $code): int
    {
        return $code >= 100 && $code <= 599
            ? $code
            : throw new InvalidArgumentException(sprintf('Invalid HTTP status code %d, expected 100-599.', $code));
    }

    private static function reason(int $code, string $reasonPhrase): string
    {
        if ($reasonPhrase === '') {
            return Status::tryFrom($code)?->reasonPhrase() ?? '';
        }

        return preg_match('/^[\x09\x20-\x7E\x80-\xFF]*$/D', $reasonPhrase) === 1
            ? $reasonPhrase
            : throw new InvalidArgumentException('Invalid reason phrase.');
    }
}
