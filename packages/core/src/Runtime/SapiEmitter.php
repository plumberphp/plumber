<?php

declare(strict_types=1);

namespace Plumber\Runtime;

use InvalidArgumentException;
use Override;
use Plumber\Runtime\Contract\EmitterInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/**
 * Sends a response through PHP's header() and output.
 */
final readonly class SapiEmitter implements EmitterInterface
{
    private const int CHUNK_SIZE = 8192;

    /**
     * @param int $chunkSize bytes read from the body per write
     *
     * @throws InvalidArgumentException if the chunk size is below 1
     */
    public function __construct(
        private int $chunkSize = self::CHUNK_SIZE,
    ) {
        if ($chunkSize < 1) {
            throw new InvalidArgumentException(sprintf(
                'The chunk size must be at least 1 byte, %d given.',
                $chunkSize,
            ));
        }
    }

    #[Override]
    public function emit(ResponseInterface $response): void
    {
        $file = '';
        $line = 0;

        if (headers_sent($file, $line)) {
            throw new RuntimeException(sprintf('Headers were already sent in %s:%d.', $file, $line));
        }

        $status = $response->getStatusCode();
        $bodiless = $status < 200 || $status === 204 || $status === 205 || $status === 304;

        foreach ($response->getHeaders() as $name => $values) {
            $name = (string) $name;
            // The server does the message framing: Transfer-Encoding is its call, and a response that has no body
            // (RFC 9110 §8.6) must not announce one; a 304 may keep the Content-Length of what it stands for.
            if (
                strcasecmp($name, 'Transfer-Encoding') === 0
                || $bodiless && $status !== 304 && strcasecmp($name, 'Content-Length') === 0
            ) {
                continue;
            }

            // Set-Cookie must never be folded, so every value is its own header line.
            $replace = strcasecmp($name, 'Set-Cookie') !== 0;

            foreach ($values as $value) {
                header("{$name}: {$value}", $replace);
                $replace = false;
            }
        }

        $reason = $response->getReasonPhrase();

        // Headers first, then the status line with its reason phrase.
        header(
            trim(sprintf('HTTP/%s %d %s', $response->getProtocolVersion(), $status, $reason)),
            replace: true,
            response_code: $status,
        );

        if ($bodiless) {
            return;
        }

        $body = $response->getBody();

        if ($body->isSeekable()) {
            $body->rewind();
        }

        while (!$body->eof()) {
            $chunk = $body->read($this->chunkSize);

            if ($chunk === '') {
                break;
            }

            echo $chunk;
        }
    }
}
