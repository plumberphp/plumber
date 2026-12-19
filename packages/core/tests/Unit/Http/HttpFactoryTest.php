<?php

declare(strict_types=1);

use Plumber\Http\Enum\FileMode;
use Plumber\Http\Enum\PhpStream;
use Plumber\Http\Factory\HttpFactory;
use Plumber\Http\Message\Request;
use Plumber\Http\Message\Response;
use Plumber\Http\Message\ServerRequest;
use Plumber\Http\Message\Stream;
use Plumber\Http\Message\UploadedFile;
use Plumber\Http\Message\Uri;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;

describe('HttpFactory', function (): void {
    it('implements all six PSR-17 factories', function (): void {
        $f = new HttpFactory();

        expect($f)->toBeInstanceOf(RequestFactoryInterface::class)
            ->toBeInstanceOf(ResponseFactoryInterface::class)
            ->toBeInstanceOf(ServerRequestFactoryInterface::class)
            ->toBeInstanceOf(StreamFactoryInterface::class)
            ->toBeInstanceOf(UploadedFileFactoryInterface::class)
            ->toBeInstanceOf(UriFactoryInterface::class);
    });

    it('creates requests from a string or Uri', function (): void {
        $f = new HttpFactory();
        $uri = new Uri('http://a.test/x');

        expect($f->createRequest('GET', 'http://a.test/'))->toBeInstanceOf(Request::class)
            ->and($f->createRequest('POST', $uri)->getUri())->toBe($uri)
            ->and($f->createRequest('GET', '/')->getMethod())->toBe('GET');
    });

    it('creates server requests with server params', function (): void {
        $r = (new HttpFactory())->createServerRequest('GET', '/', ['A' => 'b']);

        expect($r)->toBeInstanceOf(ServerRequest::class)->and($r->getServerParams())->toBe(['A' => 'b']);
        expect((new HttpFactory())->createServerRequest('GET', '/')->getServerParams())->toBe([]);
    });

    it('creates responses with default and custom reason phrases', function (): void {
        $f = new HttpFactory();

        expect($f->createResponse())->toBeInstanceOf(Response::class)
            ->and($f->createResponse()->getStatusCode())->toBe(200)
            ->and($f->createResponse()->getReasonPhrase())->toBe('OK')
            ->and($f->createResponse(404)->getReasonPhrase())->toBe('Not Found')
            ->and($f->createResponse(404, 'Missing')->getReasonPhrase())->toBe('Missing');
    });

    it('validates response status and reason phrase', function (): void {
        $f = new HttpFactory();

        expect(fn() => $f->createResponse(99))->toThrow(InvalidArgumentException::class)
            ->and(fn() => $f->createResponse(200, "x\r\ny"))->toThrow(InvalidArgumentException::class, 'reason phrase');
    });

    it('creates streams from strings', function (): void {
        $f = new HttpFactory();

        expect((string) $f->createStream('abc'))->toBe('abc')
            ->and((string) $f->createStream())->toBe('')
            ->and($f->createStream())->toBeInstanceOf(Stream::class);
    });

    it('creates streams from files with a mode', function (): void {
        $path = tempnam(sys_get_temp_dir(), 'plumber-factory-');
        file_put_contents($path, 'on disk');

        try {
            $f = new HttpFactory();

            expect((string) $f->createStreamFromFile($path))->toBe('on disk')
                ->and($f->createStreamFromFile($path, FileMode::ReadWrite)->isWritable())->toBeTrue()
                ->and($f->createStreamFromFile($path, 'r+')->isWritable())->toBeTrue()
                ->and(fn() => $f->createStreamFromFile($path . '.missing'))->toThrow(RuntimeException::class);
        } finally {
            unlink($path);
        }
    });

    it('accepts fopen()\'s b and t flags after the first letter', function (string $mode, bool $writable): void {
        $path = tempnam(sys_get_temp_dir(), 'plumber-factory-');

        try {
            $stream = new HttpFactory()->createStreamFromFile($path, $mode);

            expect($stream->isReadable())->toBeTrue()->and($stream->isWritable())->toBe($writable);
        } finally {
            unlink($path);
        }
    })->with([
        'rb' => ['rb', false],
        'rt' => ['rt', false],
        'r+b' => ['r+b', true],
        'rb+' => ['rb+', true],
    ]);

    it('refuses a mode FileMode has no case for', function (string $mode): void {
        expect(fn() => new HttpFactory()->createStreamFromFile(__FILE__, $mode))
            ->toThrow(InvalidArgumentException::class, sprintf('Invalid stream mode "%s".', $mode));
    })->with(['', 'bogus', 'zz', 'b', 'br', 'r++', 'e']);

    it('creates streams from resources', function (): void {
        $resource = fopen(PhpStream::Memory->value, FileMode::ReadWrite->value);
        fwrite($resource, 'mem');
        $s = (new HttpFactory())->createStreamFromResource($resource);

        expect((string) $s)->toBe('mem');
        expect(fn() => (new HttpFactory())->createStreamFromResource('nope'))->toThrow(InvalidArgumentException::class);
    });

    it('creates uploaded files, defaulting the size to the stream size', function (): void {
        $f = new HttpFactory();
        $stream = $f->createStream('12345');

        $a = $f->createUploadedFile($stream);
        $b = $f->createUploadedFile($stream, 99, UPLOAD_ERR_OK, 'n.txt', 'text/plain');
        $c = $f->createUploadedFile($stream, null, UPLOAD_ERR_PARTIAL);
        $d = $f->createUploadedFile($stream, 0);

        expect($a)->toBeInstanceOf(UploadedFile::class)
            ->and($a->getSize())->toBe(5)
            ->and($a->getError())->toBe(UPLOAD_ERR_OK)
            ->and($a->getStream())->toBe($stream)
            ->and($b->getSize())->toBe(99)
            ->and($d->getSize())->toBe(0)
            ->and($b->getClientFilename())->toBe('n.txt')
            ->and($b->getClientMediaType())->toBe('text/plain')
            ->and($c->getError())->toBe(UPLOAD_ERR_PARTIAL);
    });

    it('creates URIs', function (): void {
        $f = new HttpFactory();

        expect((string) $f->createUri('https://a.test/p?q'))->toBe('https://a.test/p?q')
            ->and((string) $f->createUri())->toBe('')
            ->and(fn() => $f->createUri('http://a:99999/'))->toThrow(InvalidArgumentException::class);
    });
});
