<?php

declare(strict_types=1);

namespace Plumber\Runtime;

use InvalidArgumentException;
use Override;
use Plumber\Runtime\Contract\EmitterInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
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

        $hasLength = false;
        foreach ($response->getHeaders() as $name => $values) {
            $name = (string) $name;
            $hasLength = $hasLength || strcasecmp($name, 'Content-Length') === 0;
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

        $this->emitBody($response->getBody(), announceLength: !$hasLength);
    }

    /**
     * Nothing is echoed yet, so the first chunk still decides a header: a body of known length goes out with its
     * Content-Length. Without it the server streams the response chunked, which costs a large body about a tenth of
     * its throughput under FrankenPHP. A body that ends within the first chunk is that chunk; a longer one asks the
     * stream for its size (an fstat), which only a rewound seekable body answers for every byte sent.
     */
    private function emitBody(StreamInterface $body, bool $announceLength): void
    {
        if ($body->isSeekable()) {
            $body->rewind();
        }

        $chunk = $body->eof() ? '' : $body->read($this->chunkSize);
        $length = $announceLength ? self::length($body, $chunk) : null;
        if ($length !== null) {
            header("Content-Length: {$length}");
        }

        while ($chunk !== '') {
            echo $chunk;
            $chunk = $body->eof() ? '' : $body->read($this->chunkSize);
        }
    }

    /**
     * The body's length, or null when it is unknown or the output is rewritten on its way out.
     */
    private static function length(StreamInterface $body, string $first): ?int
    {
        if (!self::outputIsPlain()) {
            return null;
        }

        if ($body->eof()) {
            return strlen($first);
        }

        return $body->isSeekable() ? $body->getSize() : null;
    }

    /**
     * Whether what is echoed reaches the client unchanged, so a Content-Length stays true: zlib.output_compression
     * or an output handler other than PHP's plain buffer (ob_gzhandler, a minifier) changes the length on the way.
     */
    private static function outputIsPlain(): bool
    {
        return (
            in_array(strtolower((string) ini_get('zlib.output_compression')), ['', '0', 'off'], strict: true)
            && array_diff(ob_list_handlers(), ['default output handler']) === []
        );
    }
}
