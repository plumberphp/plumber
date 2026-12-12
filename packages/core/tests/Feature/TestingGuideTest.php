<?php

declare(strict_types=1);

namespace Plumber\Tests\Feature\TestingGuide;

use Override;
use Plumber\Http\Factory\HttpFactory;
use Plumber\Runtime\Contract\EmitterInterface;
use Plumber\Runtime\SapiRuntime;
use Plumber\Tests\Support\RecordingLogger;
use Plumber\Tests\Support\TestApp;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

// The samples of docs/guide/testing.md and packages/core/skills/plumber-php/references/testing.md.
// Change a sample there and change it here.

final class RecordingEmitter implements EmitterInterface
{
    /** @var list<ResponseInterface> */
    public array $sent = [];

    #[Override]
    public function emit(ResponseInterface $response): void
    {
        $this->sent[] = $response;
    }
}

final class ThrowingEmitter implements EmitterInterface
{
    #[Override]
    public function emit(ResponseInterface $response): void
    {
        throw new RuntimeException('connection gone');
    }
}

beforeEach(function (): void {
    $this->server = $_SERVER;
    $this->get = $_GET;
    $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/ping?x=1', 'HTTP_HOST' => 'example.test'];
    $_GET = ['x' => '1'];
});

afterEach(function (): void {
    $_SERVER = $this->server;
    $_GET = $this->get;
});

it('runs an app through SapiRuntime with a recording emitter', function (): void {
    $app = TestApp::make();
    $app->get('/ping', static fn(): array => ['pong' => true]);

    $emitter = new RecordingEmitter();
    new SapiRuntime(emitter: $emitter)->run($app);

    expect($emitter->sent)->toHaveCount(1)
        ->and($emitter->sent[0]->getStatusCode())->toBe(200)
        ->and((string) $emitter->sent[0]->getBody())->toBe('{"pong":true}');
});

it('survives a failing emitter and logs it', function (): void {
    $logger = new RecordingLogger();
    $app = TestApp::make($logger);
    $app->get('/ping', static fn(): array => []);

    // The CLI keeps the status line an earlier test sent, so http_response_code() warns: a real request has no past.
    set_error_handler(static fn(int $no, string $message): bool => str_contains($message, 'http_response_code()'));

    try {
        new SapiRuntime(emitter: new ThrowingEmitter(), logger: $logger)->run($app);
    } finally {
        restore_error_handler();
    }

    expect($logger->records)->not->toBeEmpty();
});

it('stubs a handler inline', function (): void {
    $handler = new class implements RequestHandlerInterface {
        public ?string $path = null;

        #[Override]
        public function handle(\Psr\Http\Message\ServerRequestInterface $request): ResponseInterface
        {
            $this->path = $request->getUri()->getPath();

            return new HttpFactory()->createResponse(204);
        }
    };

    $emitter = new RecordingEmitter();
    new SapiRuntime(emitter: $emitter)->run($handler);

    expect($handler->path)->toBe('/ping')
        ->and($emitter->sent[0]->getStatusCode())->toBe(204);
});
