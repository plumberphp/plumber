<?php

declare(strict_types=1);

namespace Plumber\Runtime;

use InvalidArgumentException;
use Override;
use Plumber\Http\Enum\Status;
use Plumber\Runtime\Contract\EmitterInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * Sends a response through PHP's header() and output.
 */
// HTTP framing rules (bodiless statuses, Content-Length, Set-Cookie) and the write size: each branch is one rule.
// @mago-expect lint:cyclomatic-complexity
final readonly class SapiEmitter implements EmitterInterface
{
    private const int CHUNK_SIZE = 8_192;

    /**
     * A body of known size up to this goes out in one write: every write is a trip to the server (a cgo call under
     * FrankenPHP), and a body Responder made is already one string in memory.
     */
    private const int ONE_WRITE = 1_048_576;

    /**
     * @param ?int $chunkSize bytes read from the body per write; by default 8 KiB, or the whole body in one write
     *                        when its size is known and at most 1 MiB
     *
     * @throws InvalidArgumentException if the chunk size is below 1
     */
    public function __construct(
        private ?int $chunkSize = null,
    ) {
        if (($chunkSize ?? 1) < 1) {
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
        $bodiless =
            $status < 200
            || $status === Status::NoContent->value
            || $status === Status::ResetContent->value
            || $status === Status::NotModified->value;

        // Checked before the first header(): once the headers are out, a body that cannot be read would leave the
        // handler's headers (a Set-Cookie) on a response that fails, and LastResort could no longer answer 500.
        if (!$bodiless && !$response->getBody()->isReadable()) {
            throw new RuntimeException('The response body is not readable (write-only, closed or detached).');
        }

        $hasLength = false;
        foreach ($response->getHeaders() as $name => $values) {
            $name = (string) $name;
            $hasLength = $hasLength || strcasecmp($name, 'Content-Length') === 0;
            // The server does the message framing: Transfer-Encoding is its call, and a response that has no body
            // (RFC 9110 §8.6) must not announce one; a 304 may keep the Content-Length of what it stands for.
            if (
                strcasecmp($name, 'Transfer-Encoding') === 0
                || $bodiless && $status !== Status::NotModified->value && strcasecmp($name, 'Content-Length') === 0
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

        $size = $this->chunkSize ?? self::chunkFor($body->getSize());
        $chunk = $body->eof() ? '' : $body->read($size);
        $length = $announceLength ? self::length($body, $chunk) : null;
        if ($length !== null) {
            header("Content-Length: {$length}");
        }

        while ($chunk !== '') {
            echo $chunk;
            $chunk = $body->eof() ? '' : $body->read($size);
        }
    }

    private static function chunkFor(?int $bodySize): int
    {
        $bodySize ??= 0;

        return $bodySize > 0 && $bodySize <= self::ONE_WRITE ? $bodySize : self::CHUNK_SIZE;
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
