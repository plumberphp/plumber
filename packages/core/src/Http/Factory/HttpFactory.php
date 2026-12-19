<?php

declare(strict_types=1);

namespace Plumber\Http\Factory;

use InvalidArgumentException;
use Plumber\Http\Enum\FileMode;
use Plumber\Http\Enum\Status;
use Plumber\Http\Message\Request;
use Plumber\Http\Message\Response;
use Plumber\Http\Message\ServerRequest;
use Plumber\Http\Message\Stream;
use Plumber\Http\Message\UploadedFile;
use Plumber\Http\Message\Uri;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Message\UriFactoryInterface;
use Psr\Http\Message\UriInterface;
use RuntimeException;

use function sprintf;
use function str_replace;
use function substr;

use const UPLOAD_ERR_OK;

/**
 * All six PSR-17 factories in one class.
 */
final class HttpFactory implements
    RequestFactoryInterface,
    ResponseFactoryInterface,
    ServerRequestFactoryInterface,
    StreamFactoryInterface,
    UploadedFileFactoryInterface,
    UriFactoryInterface
{
    #[\Override]
    public function createRequest(string $method, $uri): RequestInterface
    {
        return new Request($method, $uri);
    }

    #[\Override]
    public function createServerRequest(string $method, $uri, array $serverParams = []): ServerRequestInterface
    {
        return new ServerRequest($method, $uri, $serverParams);
    }

    #[\Override]
    public function createResponse(int $code = Status::Ok->value, string $reasonPhrase = ''): ResponseInterface
    {
        return new Response($code, reasonPhrase: $reasonPhrase);
    }

    #[\Override]
    public function createStream(string $content = ''): StreamInterface
    {
        return Stream::fromString($content);
    }

    /**
     * Takes a FileMode case, or the fopen() mode string a PSR-17 caller passes. A `b` or `t` after its first letter is
     * accepted and dropped: the file opens as binary, PHP's default, so `t` doesn't turn on Windows's line-ending
     * translation.
     *
     * @throws InvalidArgumentException for a mode string FileMode has no case for
     * @throws RuntimeException when the file cannot be opened
     */
    #[\Override]
    public function createStreamFromFile(string $filename, FileMode|string $mode = FileMode::Read): StreamInterface
    {
        if ($mode instanceof FileMode) {
            return Stream::fromFile($filename, $mode);
        }

        $base =
            substr($mode, offset: 0, length: 1)
            . str_replace(search: ['b', 't'], replace: '', subject: substr($mode, offset: 1));

        return Stream::fromFile(
            $filename,
            FileMode::tryFrom($base) ?? throw new InvalidArgumentException(sprintf('Invalid stream mode "%s".', $mode)),
        );
    }

    #[\Override]
    public function createStreamFromResource($resource): StreamInterface
    {
        return new Stream($resource);
    }

    #[\Override]
    public function createUploadedFile(
        StreamInterface $stream,
        ?int $size = null,
        int $error = UPLOAD_ERR_OK,
        ?string $clientFilename = null,
        ?string $clientMediaType = null,
    ): UploadedFileInterface {
        return new UploadedFile($stream, $size ?? $stream->getSize(), $error, $clientFilename, $clientMediaType);
    }

    #[\Override]
    public function createUri(string $uri = ''): UriInterface
    {
        return new Uri($uri);
    }
}
