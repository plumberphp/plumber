<?php

declare(strict_types=1);

namespace Plumber\Tests\Feature\TestingGuide;

use Override;
use Plumber\App;
use Plumber\Http\Exception\HttpException;
use Plumber\Http\Factory\HttpFactory;
use Plumber\Http\Message\Stream;
use Plumber\Middleware\JsonBodyParser;
use Plumber\Runtime\Contract\EmitterInterface;
use Plumber\Runtime\SapiRuntime;
use Plumber\Tests\Support\ErrorLog;
use Plumber\Tests\Support\RecordingLogger;
use Plumber\Tests\Support\TestApp;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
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

interface NoteStore
{
    /** @return list<string> */
    public function all(): array;
}

final readonly class DiskNoteStore implements NoteStore
{
    #[Override]
    public function all(): array
    {
        throw new RuntimeException('The test reached the real store.');
    }
}

final readonly class MemoryNoteStore implements NoteStore
{
    #[Override]
    public function all(): array
    {
        return ['milk'];
    }
}

/**
 * The page requires the starter's bootstrap.php, which examples/starter/tests runs; this stands in for it with the
 * same key check and route.
 */
function notesApp(): App
{
    $app = TestApp::make();
    $app->middleware(JsonBodyParser::class);
    $app->middleware(static function (ServerRequestInterface $request, RequestHandlerInterface $next) {
        $key = (string) getenv('API_KEY');

        return $key !== '' && hash_equals("Bearer {$key}", $request->getHeaderLine('Authorization'))
            ? $next->handle($request)
            : throw new HttpException(401);
    });
    $app->post('/notes', static fn(ServerRequestInterface $request): ResponseInterface => new HttpFactory()
        ->createResponse(201)
        ->withBody(Stream::fromString(json_encode($request->getParsedBody(), JSON_THROW_ON_ERROR))));

    return $app;
}

/**
 * Runs $work while the CLI's "http_response_code() has no effect" warning is ignored: an earlier test's emitter
 * already sent a status line, and the process keeps it. A real request has no such past.
 */
function serving(\Closure $work): void
{
    set_error_handler(static fn(int $no, string $message): bool => str_contains($message, 'http_response_code()'));

    try {
        $work();
    } finally {
        restore_error_handler();
    }
}

beforeEach(function (): void {
    $this->server = $_SERVER;
    $this->get = $_GET;
    $this->apiKey = getenv('API_KEY');
});

afterEach(function (): void {
    $_SERVER = $this->server;
    $_GET = $this->get;
    putenv($this->apiKey === false ? 'API_KEY' : "API_KEY={$this->apiKey}");
});

it('sends a request through handle() and asserts on the response', function (): void {
    putenv('API_KEY=test-key');
    $app = notesApp();

    $request = new HttpFactory()->createServerRequest('POST', '/notes')
        ->withHeader('Authorization', 'Bearer ' . getenv('API_KEY'))
        ->withHeader('Content-Type', 'application/json')
        ->withBody(Stream::fromString('{"text":"milk"}'));

    $response = $app->handle($request);

    expect($response->getStatusCode())->toBe(201)
        ->and((string) $response->getBody())->toBe('{"text":"milk"}')
        ->and($app->handle($request->withoutHeader('Authorization'))->getStatusCode())->toBe(401);
});

it('reads the query from withQueryParams(), never from the URI of a factory-made request', function (): void {
    $app = TestApp::make();
    $app->get('/users/{id}', static fn(ServerRequestInterface $request): array => $request->getQueryParams());
    $request = new HttpFactory()->createServerRequest('GET', '/users/9?fields=name');

    expect((string) $app->handle($request)->getBody())->toBe('[]')
        ->and((string) $app->handle($request->withQueryParams(['fields' => 'name']))->getBody())
        ->toBe('{"fields":"name"}');
});

it('swaps a collaborator with instance() or set() before the first request', function (): void {
    $app = TestApp::make();
    $app->container->set(NoteStore::class, static fn(): NoteStore => new DiskNoteStore());
    $app->get('/notes', static fn(NoteStore $notes): array => $notes->all());

    $app->container->instance(NoteStore::class, new MemoryNoteStore());

    $other = TestApp::make();
    $other->container->set(NoteStore::class, static fn(): NoteStore => new DiskNoteStore());
    $other->get('/notes', static fn(NoteStore $notes): array => $notes->all());
    $other->container->set(NoteStore::class, static fn(): NoteStore => new MemoryNoteStore());

    $request = new HttpFactory()->createServerRequest('GET', '/notes');

    expect((string) $app->handle($request)->getBody())->toBe('["milk"]')
        ->and((string) $other->handle($request)->getBody())->toBe('["milk"]');
});

it('runs an app through SapiRuntime with a recording emitter', function (): void {
    $app = TestApp::make();
    $app->get('/health', static fn(): array => ['status' => 'ok']);

    $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/health'];
    new SapiRuntime(emitter: $emitter = new RecordingEmitter())->run($app);

    expect($emitter->sent)->toHaveCount(1)
        ->and($emitter->sent[0]->getStatusCode())->toBe(200)
        ->and((string) $emitter->sent[0]->getBody())->toBe('{"status":"ok"}');
});

it('builds the request from $_SERVER and $_GET, as the skill sets them', function (): void {
    $app = TestApp::make();
    $app->get('/ping', static fn(ServerRequestInterface $request): array => $request->getQueryParams());

    $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/ping?x=1', 'HTTP_HOST' => 'example.test'];
    $_GET = ['x' => '1'];
    $emitter = new RecordingEmitter();
    new SapiRuntime(emitter: $emitter)->run($app);

    expect($emitter->sent[0]->getStatusCode())->toBe(200)
        ->and((string) $emitter->sent[0]->getBody())->toBe('{"x":"1"}');
});

it('survives a failing emitter and logs one critical record through the logger it is given', function (): void {
    $logger = new RecordingLogger();
    $app = TestApp::make($logger);
    $app->get('/ping', static fn(): array => []);
    $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/ping'];

    serving(static fn() => new SapiRuntime(emitter: new ThrowingEmitter())->run($app, $logger));

    expect($logger->at('critical'))->toHaveCount(1)
        ->and($logger->records)->toHaveCount(1);
});

it('writes one error_log() line for a failure when it is given no logger', function (): void {
    $handler = new class implements RequestHandlerInterface {
        #[Override]
        public function handle(ServerRequestInterface $request): ResponseInterface
        {
            throw new RuntimeException('handler down');
        }
    };
    $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/ping'];

    $log = '';
    serving(static function () use ($handler, &$log): void {
        $log = ErrorLog::capture(static fn() => new SapiRuntime(emitter: new RecordingEmitter())->run($handler));
    });

    expect($log)->toContain('RuntimeException: handler down')
        ->and(substr_count($log, "\n"))->toBe(1);
});

it('runs any request handler, not only an App', function (): void {
    $handler = new class implements RequestHandlerInterface {
        public ?string $path = null;

        #[Override]
        public function handle(ServerRequestInterface $request): ResponseInterface
        {
            $this->path = $request->getUri()->getPath();

            return new HttpFactory()->createResponse(204);
        }
    };
    $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/ping?x=1', 'HTTP_HOST' => 'example.test'];

    $emitter = new RecordingEmitter();
    new SapiRuntime(emitter: $emitter)->run($handler);

    expect($handler->path)->toBe('/ping')
        ->and($emitter->sent[0]->getStatusCode())->toBe(204);
});
