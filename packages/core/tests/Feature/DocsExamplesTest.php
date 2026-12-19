<?php

declare(strict_types=1);

namespace Plumber\Tests\Feature\DocsExamples;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use JsonSerializable;
use LogicException;
use Plumber\App;
use Plumber\Container\Container;
use Plumber\Container\Exception\ContainerException;
use Plumber\Container\Exception\NotFoundException;
use Plumber\Contract\ExtensionInterface;
use Plumber\Database\Contract\DatabaseInterface;
use Plumber\Database\Database;
use Plumber\Database\Driver\Sqlite;
use Plumber\Http\Enum\Method;
use Plumber\Http\Enum\Status;
use Plumber\Http\Exception\HttpException;
use Plumber\Http\Factory\HttpFactory;
use Plumber\Http\Responder;
use Plumber\Http\ServerRequestCreator;
use Plumber\Log\ErrorLogger;
use Plumber\Middleware\JsonBodyParser;
use Plumber\Result\Result;
use Plumber\Routing\Attribute\Route;
use Plumber\Routing\Contract\RouterInterface;
use Plumber\Routing\Router;
use Plumber\Runtime\Contract\RuntimeInterface;
use Plumber\Runtime\LastResort;
use Plumber\Runtime\SapiEmitter;
use Plumber\Tests\Support\ErrorLog;
use Plumber\Tests\Support\RecordingLogger;
use Plumber\Tests\Support\Requests;
use Plumber\Tests\Support\TestApp;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Stringable;

use function Plumber\Result\err;
use function Plumber\Result\ok;

// The inline samples of docs/index.md, docs/guide/{routing,handlers,middleware,container,error-handling,worker-mode,
// packages,architecture}.md, docs/reference/security.md and docs/reference/benchmarks.md, with the output and the
// claims the pages print. Change a sample there and change it here. docs/guide/testing.md's samples are in
// TestingGuideTest; docs/guide/getting-started.md imports examples/starter, which its own tests run.

// routing.md

final readonly class UserController
{
    /** @return array{id: int} */
    #[Route(Method::Get, '/users/{id:\d+}', name: 'users.show')]
    public function show(int $id): array
    {
        return ['id' => $id];
    }

    /** @return array{stored: true} */
    public function store(): array
    {
        return ['stored' => true];
    }

    /** @return array{updated: int} */
    public function update(int $id): array
    {
        return ['updated' => $id];
    }

    public function destroy(): null
    {
        return null;
    }
}

final readonly class ReportController
{
    /** @return array{report: string} */
    public function daily(): array
    {
        return ['report' => 'daily'];
    }
}

final readonly class WebhookHandler
{
    public function __invoke(): string
    {
        return 'received';
    }
}

final readonly class SearchHandler
{
    /** @return array{results: list<never>} */
    public function __invoke(): array
    {
        return ['results' => []];
    }
}

final class Unrouted
{
    /** @return array{} */
    public function index(): array
    {
        return [];
    }
}

// handlers.md

enum Format: string
{
    case Iso = 'iso';
    case Unix = 'unix';
}

interface Clock
{
    public function now(): DateTimeImmutable;
}

final readonly class FixedClock implements Clock
{
    #[\Override]
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('@1767323045');
    }
}

final readonly class SystemClock implements Clock
{
    #[\Override]
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable();
    }
}

interface NoteRepository
{
    /** @return array<string, mixed>|null */
    public function find(int $id): ?array;
}

final readonly class MemoryNoteRepository implements NoteRepository
{
    #[\Override]
    public function find(int $id): ?array
    {
        return $id === 1 ? ['id' => 1, 'text' => 'milk'] : null;
    }
}

final readonly class NoteController
{
    public function __construct(
        private NoteRepository $notes,
    ) {}

    /** @return array<string, mixed> */
    #[Route(Method::Get, '/notes/{id:\d+}', name: 'notes.show')]
    public function show(int $id): array
    {
        return $this->notes->find($id) ?? throw new HttpException(Status::NotFound, "Note {$id} not found.");
    }
}

final readonly class Total implements JsonSerializable
{
    /** @return array{total: int} */
    #[\Override]
    public function jsonSerialize(): array
    {
        return ['total' => 3];
    }
}

final readonly class Greeting implements Stringable
{
    #[\Override]
    public function __toString(): string
    {
        return 'hello';
    }
}

// middleware.md: copies of examples/app/src/Http/Middleware/{RequestId,RequireApiKey}.php, which the page imports.

final readonly class RequestId implements MiddlewareInterface
{
    #[\Override]
    public function process(Request $request, Handler $handler): Response
    {
        $id = $request->getHeaderLine('x-request-id');
        if (preg_match('/^[\w-]{1,64}$/', $id) !== 1) {
            $id = bin2hex(random_bytes(8));
        }

        return $handler->handle($request->withAttribute('request_id', $id))->withHeader('x-request-id', $id);
    }
}

final readonly class RequireApiKey implements MiddlewareInterface
{
    public function __construct(
        #[\SensitiveParameter]
        private string $apiKey,
    ) {}

    #[\Override]
    public function process(Request $request, Handler $handler): Response
    {
        $m = [];
        $presented = preg_match('/^Bearer +(\S+)$/iD', $request->getHeaderLine('authorization'), $m) === 1
            ? $m[1]
            : null;

        if ($this->apiKey === '' || $presented === null || !hash_equals($this->apiKey, $presented)) {
            throw new HttpException(Status::Unauthorized, headers: ['www-authenticate' => 'Bearer']);
        }

        return $handler->handle($request);
    }
}

/** Counts its instances: a middleware listed by name is built per request unless it is bound with set(). */
final class Counted implements MiddlewareInterface
{
    public static int $built = 0;

    public function __construct()
    {
        self::$built++;
    }

    #[\Override]
    public function process(Request $request, Handler $handler): Response
    {
        return $handler->handle($request);
    }
}

// container.md: the page's Mailer has private properties; these are public so the test can read them.

interface Transport {}

final readonly class SmtpTransport implements Transport {}

final readonly class Mailer
{
    public function __construct(
        public Transport $transport,
        public ?LoggerInterface $logger = null,
        public string $from = 'noreply@example.com',
        public DateTimeZone $zone = new DateTimeZone('UTC'),
    ) {}
}

final readonly class Notifier
{
    public function __construct(
        public ?Transport $transport,
    ) {}
}

final readonly class ReportBuilder
{
    public function __construct(
        public Clock $clock,
    ) {}
}

// error-handling.md

enum NoteError
{
    case Blank;
    case Taken;
}

interface NoteStore
{
    /** @return Result<array{id: int, title: string}, NoteError> */
    public function add(string $title): Result;
}

final class MemoryNoteStore implements NoteStore
{
    /** @var list<string> */
    private array $titles = [];

    #[\Override]
    public function add(string $title): Result
    {
        $title = trim($title);

        return match (true) {
            $title === '' => err(NoteError::Blank),
            in_array($title, $this->titles, true) => err(NoteError::Taken),
            default => ok(['id' => array_push($this->titles, $title), 'title' => $title]),
        };
    }
}

// worker-mode.md

final class CurrentUser
{
    public ?string $name = null;
}

// packages.md

interface HealthCheck
{
    public function ok(): bool;
}

final readonly class AlwaysUp implements HealthCheck
{
    #[\Override]
    public function ok(): bool
    {
        return true;
    }
}

final readonly class AlwaysDown implements HealthCheck
{
    #[\Override]
    public function ok(): bool
    {
        return false;
    }
}

final readonly class HealthExtension implements ExtensionInterface
{
    #[\Override]
    public function register(App $app): void
    {
        $app->container->fallback([
            HealthCheck::class => static fn(): HealthCheck => new AlwaysUp(),
        ]);
        $app->get('/health', static fn(HealthCheck $check): array => ['ok' => $check->ok()]);
    }
}

// architecture.md: next_request() stands in for the server's "wait for the next request" call.

final class Loop
{
    public static int $requests = 0;
}

function next_request(): bool
{
    return Loop::$requests-- > 0;
}

final readonly class LoopRuntime implements RuntimeInterface
{
    #[\Override]
    public function run(Handler $handler, ?LoggerInterface $logger = null): void
    {
        while (next_request()) { // your server's "wait for the next request" call
            LastResort::serve(function () use ($handler): void {
                new SapiEmitter()->emit($handler->handle(new ServerRequestCreator()->fromGlobals()));
            }, $logger);
        }
    }
}

/**
 * @param array<string, string> $headers
 *
 * @return array{int, string}
 */
function send(App $app, string $method, string $uri, array $headers = [], ?string $body = null): array
{
    $response = $app->handle(Requests::make($method, $uri, $headers, $body));

    return [$response->getStatusCode(), (string) $response->getBody()];
}

/**
 * Runs $work with the given environment variables set, then puts the previous values back.
 *
 * @param array<string, string> $variables
 */
function withEnvironment(array $variables, Closure $work): void
{
    $previous = array_map(getenv(...), array_combine(array_keys($variables), array_keys($variables)));
    foreach ($variables as $name => $value) {
        putenv("{$name}={$value}");
    }

    try {
        $work();
    } finally {
        foreach ($previous as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
    }
}

describe('index: thirty seconds of code', function (): void {
    it('answers the requests the home page sends', function (): void {
        $app = new App();

        $app->middleware(JsonBodyParser::class);
        $app->get('/hello/{name?}', static fn(string $name = 'world'): array => ['message' => "Hello, {$name}!"]);
        $app->get('/users/{id:\d+}', static fn(int $id): array => ['id' => $id]);
        $app->post('/echo', static fn(Request $request): array => (array) $request->getParsedBody());

        expect(send($app, 'GET', '/hello/plumber'))
            ->toBe([200, '{"message":"Hello, plumber!"}'])
            ->and(send($app, 'GET', '/hello'))
            ->toBe([200, '{"message":"Hello, world!"}'])
            ->and(send($app, 'GET', '/users/7'))
            ->toBe([200, '{"id":7}'])
            ->and(send($app, 'GET', '/users/abc'))
            ->toBe([404, '{"error":"Not Found"}'])
            ->and(send($app, 'POST', '/echo', ['Content-Type' => 'application/json'], '{"a":[1,2]}'))
            ->toBe([200, '{"a":[1,2]}']);
    });
});

describe('routing', function (): void {
    it('registers the routes of the first sample, each for its methods', function (): void {
        $app = TestApp::make();
        $app->get('/ping', static fn(): string => 'pong');
        $app->post('/users', [UserController::class, 'store']);
        $app->put('/users/{id:\d+}', [UserController::class, 'update']);
        $app->any('/webhook', WebhookHandler::class); // all seven methods
        $app->map([Method::Get, Method::Post], '/search', SearchHandler::class); // a chosen set

        $webhook = array_map(
            static fn(Method $method): int => $app->handle(Requests::make($method->value, '/webhook'))->getStatusCode(),
            Method::cases(),
        );

        expect(send($app, 'GET', '/ping'))
            ->toBe([200, 'pong'])
            ->and(send($app, 'POST', '/users'))
            ->toBe([200, '{"stored":true}'])
            ->and(send($app, 'PUT', '/users/7'))
            ->toBe([200, '{"updated":7}'])
            ->and($webhook)
            ->toBe(array_fill(0, 7, 200))
            ->and(send($app, 'POST', '/search'))
            ->toBe([200, '{"results":[]}'])
            ->and(send($app, 'PUT', '/search'))
            ->toBe([405, '{"error":"Method Not Allowed"}']);
    });

    it('leaves an absent optional placeholder out, so a parameter without a default is a logged 500', function (): void {
        $logger = new RecordingLogger();
        $app = TestApp::make($logger);
        $app->get('/posts/{slug?}', static fn(?string $slug = null): array => ['slug' => $slug]);
        $app->get('/drafts/{slug?}', static fn(string $slug): array => ['slug' => $slug]);

        expect(send($app, 'GET', '/posts'))
            ->toBe([200, '{"slug":null}'])
            ->and(send($app, 'GET', '/posts/hello'))
            ->toBe([200, '{"slug":"hello"}'])
            ->and(send($app, 'GET', '/drafts'))
            ->toBe([500, '{"error":"Internal Server Error"}'])
            ->and($logger->at('error'))
            ->toHaveCount(1);
    });

    it('matches the percent-encoded path, decodes the values, and refuses a broken pattern at boot', function (): void {
        $app = TestApp::make();
        $app->get('/caf%C3%A9/{name}', static fn(string $name): array => ['name' => $name]);

        expect(send($app, 'GET', '/caf%C3%A9/a%2Fb'))
            ->toBe([200, '{"name":"a/b"}'])
            ->and(static fn() => $app->get('/files/{name:[a-z}', static fn(): null => null))
            ->toThrow(InvalidArgumentException::class, 'missing terminating ]')
            ->and(static fn() => $app->get('/files/{1name}', static fn(): null => null))
            ->toThrow(InvalidArgumentException::class, 'invalid parameter name 1name');
    });

    it('lets the first matching route win, and refuses a route that is never reached', function (): void {
        $app = TestApp::make();
        $app->get('/users/me', static fn(): array => ['me' => true]);
        $app->get('/users/{id:\d+}', static fn(int $id): array => ['id' => $id]);

        $shadowed = TestApp::make();
        $shadowed->get('/users/{id}', static fn(string $id): array => ['id' => $id]);
        $shadowed->get('/users/{name}', static fn(string $name): array => ['name' => $name]);

        expect(send($app, 'GET', '/users/me'))
            ->toBe([200, '{"me":true}'])
            ->and(send($app, 'GET', '/users/7'))
            ->toBe([200, '{"id":7}'])
            ->and(static fn() => $shadowed->router->compile())
            ->toThrow(LogicException::class, 'GET /users/{name} is never reached');
    });

    it('answers HEAD from a GET route, 405 with Allow, 404, 501, and leaves OPTIONS to you', function (): void {
        $app = TestApp::make();
        $app->get('/ping', static fn(): string => 'pong');
        $head = $app->handle(Requests::make('HEAD', '/ping'));
        $options = $app->handle(Requests::make('OPTIONS', '/ping'));

        expect([$head->getStatusCode(), (string) $head->getBody(), $head->getHeaderLine('Content-Length')])
            ->toBe([200, '', '4'])
            ->and(send($app, 'POST', '/ping'))
            ->toBe([405, '{"error":"Method Not Allowed"}'])
            ->and([$options->getStatusCode(), $options->getHeaderLine('Allow')])
            ->toBe([405, 'GET, HEAD'])
            ->and(send($app, 'GET', '/pong'))
            ->toBe([404, '{"error":"Not Found"}'])
            ->and(send($app, 'PURGE', '/ping'))
            ->toBe([501, '{"error":"Not Implemented"}']);
    });

    it('runs the group middleware for every route of the nested groups', function (): void {
        withEnvironment(['API_KEY' => 'k'], static function (): void {
            $app = TestApp::make();
            $app->container->set(
                RequireApiKey::class,
                static fn(): RequireApiKey => new RequireApiKey((string) getenv('API_KEY')),
            );

            $app->group('/admin', static function (Router $routes): void {
                $routes->delete('/users/{id:\d+}', [UserController::class, 'destroy']);
                $routes->group('/reports', static function (Router $routes): void {
                    $routes->get('/daily', [ReportController::class, 'daily']);
                });
            }, middleware: [RequireApiKey::class]);

            $key = ['Authorization' => 'Bearer k'];

            expect(send($app, 'DELETE', '/admin/users/7'))
                ->toBe([401, '{"error":"Unauthorized"}'])
                ->and(send($app, 'GET', '/admin/reports/daily'))
                ->toBe([401, '{"error":"Unauthorized"}'])
                ->and(send($app, 'DELETE', '/admin/users/7', $key))
                ->toBe([204, ''])
                ->and(send($app, 'GET', '/admin/reports/daily', $key))
                ->toBe([200, '{"report":"daily"}']);
        });
    });

    it('registers an attribute route with controllers(), and refuses a class without one', function (): void {
        $app = TestApp::make();
        $app->controllers(UserController::class);

        expect(send($app, 'GET', '/users/42'))
            ->toBe([200, '{"id":42}'])
            ->and($app->router->url('users.show', ['id' => 42]))
            ->toBe('/users/42')
            ->and(static fn() => $app->controllers(Unrouted::class))
            ->toThrow(LogicException::class, 'has no #[');
    });

    it('builds URLs from a route name, and throws for an unknown name, a missing parameter or a shared name', function (): void {
        $app = TestApp::make();
        $app->get('/users/{id:\d+}', [UserController::class, 'show'])->name('users.show');

        $twice = TestApp::make();
        $twice->get('/a', static fn(): null => null)->name('home');
        $twice->get('/b', static fn(): null => null)->name('home');

        expect($app->router->url('users.show', ['id' => 42]))
            ->toBe('/users/42')
            ->and($app->router->url('users.show', ['id' => 42, 'fields' => 'name']))
            ->toBe('/users/42?fields=name')
            ->and(static fn() => $app->router->url('users.list'))
            ->toThrow(InvalidArgumentException::class, 'No route is named users.list.')
            ->and(static fn() => $app->router->url('users.show'))
            ->toThrow(InvalidArgumentException::class, 'Missing route parameter id.')
            ->and(static fn() => $twice->router->compile())
            ->toThrow(LogicException::class, 'Two routes are named "home"');
    });
});

describe('handlers', function (): void {
    it('fills an enum from the path and a service from the container', function (): void {
        $app = TestApp::make();
        $app->container->set(Clock::class, static fn(): Clock => new FixedClock());

        $app->get('/time/{format}', static fn(Format $format, Clock $clock): array => [
            'now' => $format === Format::Unix ? $clock->now()->getTimestamp() : $clock->now()->format(DATE_ATOM),
        ]);

        expect(send($app, 'GET', '/time/unix'))
            ->toBe([200, '{"now":1767323045}'])
            ->and(send($app, 'GET', '/time/iso'))
            ->toBe([200, '{"now":"2026-01-02T03:04:05+00:00"}'])
            ->and(send($app, 'GET', '/time/nope'))
            ->toBe([404, '{"error":"Not Found"}']);
    });

    it('casts a route parameter from its canonical spelling only, and answers 404 for anything else', function (): void {
        $app = TestApp::make();
        $app->get('/int/{v}', static fn(int $v): array => ['v' => $v]);
        $app->get('/float/{v}', static fn(float $v): array => ['v' => $v]);
        $app->get('/bool/{v}', static fn(bool $v): array => ['v' => $v]);
        $app->get('/union/{v}', static fn(int|string $v): array => ['v' => $v]);

        expect(send($app, 'GET', '/int/-7'))
            ->toBe([200, '{"v":-7}'])
            ->and(send($app, 'GET', '/int/042'))
            ->toBe([404, '{"error":"Not Found"}'])
            ->and(send($app, 'GET', '/int/+42'))
            ->toBe([404, '{"error":"Not Found"}'])
            ->and(send($app, 'GET', '/float/1.5'))
            ->toBe([200, '{"v":1.5}'])
            ->and(send($app, 'GET', '/float/1e3'))
            ->toBe([404, '{"error":"Not Found"}'])
            ->and(send($app, 'GET', '/bool/0'))
            ->toBe([200, '{"v":false}'])
            ->and(send($app, 'GET', '/bool/yes'))
            ->toBe([404, '{"error":"Not Found"}'])
            ->and(send($app, 'GET', '/union/42'))
            ->toBe([200, '{"v":42}'])
            ->and(send($app, 'GET', '/union/abc'))
            ->toBe([200, '{"v":"abc"}']);
    });

    it('builds the controller with its repository, and answers a missing note with 404', function (): void {
        $app = TestApp::make();
        $app->container->set(NoteRepository::class, static fn(): NoteRepository => new MemoryNoteRepository());
        $app->controllers(NoteController::class);

        expect(send($app, 'GET', '/notes/1'))
            ->toBe([200, '{"id":1,"text":"milk"}'])
            ->and(send($app, 'GET', '/notes/9'))
            ->toBe([404, '{"error":"Note 9 not found."}'])
            ->and($app->router->url('notes.show', ['id' => 1]))
            ->toBe('/notes/1');
    });

    it('turns each return value into the response the table lists, and anything else into a 500', function (): void {
        $logger = new RecordingLogger();
        $app = TestApp::make($logger);
        $app->get('/response', static fn(ResponseFactoryInterface $f): ResponseInterface => $f->createResponse(418));
        $app->get('/array', static fn(): array => ['total' => 3]);
        $app->get('/serializable', static fn(): Total => new Total());
        $app->get('/string', static fn(): string => 'hello');
        $app->get('/stringable', static fn(): Greeting => new Greeting());
        $app->get('/null', static fn(): null => null);
        $app->get('/int', static fn(): int => 3);
        $app->get('/bool', static fn(): bool => true);
        $app->get('/result', static fn(): Result => ok(['total' => 3]));
        $text = $app->handle(Requests::make('GET', '/stringable'));

        expect(send($app, 'GET', '/response'))
            ->toBe([418, ''])
            ->and(send($app, 'GET', '/array'))
            ->toBe([200, '{"total":3}'])
            ->and(send($app, 'GET', '/serializable'))
            ->toBe([200, '{"total":3}'])
            ->and(send($app, 'GET', '/string'))
            ->toBe([200, 'hello'])
            ->and([(string) $text->getBody(), $text->getHeaderLine('Content-Type')])
            ->toBe(['hello', 'text/plain; charset=utf-8'])
            ->and(send($app, 'GET', '/null'))
            ->toBe([204, ''])
            ->and(send($app, 'GET', '/int'))
            ->toBe([500, '{"error":"Internal Server Error"}'])
            ->and(send($app, 'GET', '/bool'))
            ->toBe([500, '{"error":"Internal Server Error"}'])
            ->and(send($app, 'GET', '/result'))
            ->toBe([500, '{"error":"Internal Server Error"}'])
            ->and($logger->at('error'))
            ->toHaveCount(3);
    });

    it('answers with the status and headers given to Responder', function (): void {
        $app = TestApp::make();
        $app->post('/jobs', static fn(Responder $respond): Response => $respond->json(['id' => 7], Status::Accepted, [
            'location' => '/jobs/7',
        ]));
        $app->get('/text', static fn(Responder $respond): Response => $respond->text('created', Status::Created));
        $app->get('/none', static fn(Responder $respond): Response => $respond->noContent());
        $app->get('/away', static fn(Responder $respond): Response => $respond->redirect('/login', Status::SeeOther));
        $job = $app->handle(Requests::make('POST', '/jobs'));
        $away = $app->handle(Requests::make('GET', '/away'));

        expect([$job->getStatusCode(), (string) $job->getBody(), $job->getHeaderLine('location')])
            ->toBe([202, '{"id":7}', '/jobs/7'])
            ->and(send($app, 'GET', '/text'))
            ->toBe([201, 'created'])
            ->and(send($app, 'GET', '/none'))
            ->toBe([204, ''])
            ->and([$away->getStatusCode(), $away->getHeaderLine('Location')])
            ->toBe([303, '/login']);
    });

    it('encodes JSON with slashes, Unicode and zero fractions kept, bad UTF-8 replaced, and INF as a 500', function (): void {
        $app = TestApp::make();
        $app->get('/json', static fn(): array => ['path' => '/a/b', 'name' => 'café', 'price' => 1.0, 'raw' => "a\xB1b"]);
        $app->get('/inf', static fn(): array => ['v' => INF]);

        expect(send($app, 'GET', '/json'))
            ->toBe([200, "{\"path\":\"/a/b\",\"name\":\"café\",\"price\":1.0,\"raw\":\"a\u{FFFD}b\"}"])
            ->and(send($app, 'GET', '/inf'))
            ->toBe([500, '{"error":"Internal Server Error"}']);
    });
});

describe('middleware', function (): void {
    it('runs each tier of the sample: global, group and route', function (): void {
        withEnvironment(['API_KEY' => 'k'], static function (): void {
            $container = new Container();
            $container->instance(LoggerInterface::class, new RecordingLogger());
            $container->set(RequireApiKey::class, static fn(): RequireApiKey => new RequireApiKey((string) getenv('API_KEY')));
            $app = new App($container);

            $app->middleware(RequestId::class, JsonBodyParser::class);

            $app->group('/admin', static function (Router $routes): void {
                $routes->get('/ping', static fn(): array => ['ok' => true]);
            }, middleware: [RequireApiKey::class]);

            $app->get('/report', static fn(): array => ['total' => 3])->middleware(
                static fn(ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface
                    => $next->handle($request)->withHeader('cache-control', 'no-store'),
            );

            $report = $app->handle(Requests::make('GET', '/report'));
            $ping = $app->handle(Requests::make('GET', '/admin/ping', ['Authorization' => 'Bearer k', 'X-Request-Id' => 'r-1']));
            $refused = $app->handle(Requests::make('GET', '/admin/ping'));

            expect([(string) $report->getBody(), $report->getHeaderLine('cache-control')])
                ->toBe(['{"total":3}', 'no-store'])
                ->and($report->getHeaderLine('x-request-id'))
                ->toMatch('/^[0-9a-f]{16}$/')
                ->and([(string) $ping->getBody(), $ping->getHeaderLine('x-request-id')])
                ->toBe(['{"ok":true}', 'r-1'])
                ->and([$refused->getStatusCode(), $refused->getHeaderLine('www-authenticate')])
                ->toBe([401, 'Bearer'])
                ->and(send($app, 'GET', '/admin/missing'))
                ->toBe([404, '{"error":"Not Found"}']);
        });
    });

    it('leaves the global middleware\'s headers off an error response, and puts the outer ones on every response', function (): void {
        $app = TestApp::make();
        $app->outerMiddleware(static fn(Request $request, Handler $next): Response => $next->handle($request)->withHeader('x-outer', 'yes'));
        $app->middleware(static fn(Request $request, Handler $next): Response => $next->handle($request)->withHeader('x-global', 'yes'));
        $app->get('/ok', static fn(): array => []);
        $app->get('/boom', static fn(): never => throw new RuntimeException('oops'));

        $headers = static function (string $path) use ($app): array {
            $response = $app->handle(Requests::make('GET', $path));

            return [$response->getStatusCode(), $response->getHeaderLine('x-outer'), $response->getHeaderLine('x-global')];
        };

        expect($headers('/ok'))
            ->toBe([200, 'yes', 'yes'])
            ->and($headers('/missing'))
            ->toBe([404, 'yes', ''])
            ->and($headers('/boom'))
            ->toBe([500, 'yes', '']);
    });

    it('builds a middleware listed by name for every request, and a set() one once', function (): void {
        $built = static function (bool $shared): int {
            Counted::$built = 0;
            $app = TestApp::make();
            if ($shared) {
                $app->container->set(Counted::class, static fn(): Counted => new Counted());
            }
            $app->middleware(Counted::class);
            $app->get('/ok', static fn(): array => []);
            send($app, 'GET', '/ok');
            send($app, 'GET', '/ok');

            return Counted::$built;
        };

        expect([$built(false), $built(true)])->toBe([2, 1]);
    });

    it('decodes JSON within the limits JsonBodyParser is given, and passes other requests through', function (): void {
        $app = TestApp::make();
        $app->middleware(new JsonBodyParser(maxBytes: 65_536, maxDepth: 32));
        $app->post('/echo', static fn(Request $request): array => ['body' => $request->getParsedBody()]);
        $json = ['Content-Type' => 'application/json'];

        expect(send($app, 'POST', '/echo', ['Content-Type' => 'application/merge-patch+json'], '{"a":1}'))
            ->toBe([200, '{"body":{"a":1}}'])
            ->and(send($app, 'POST', '/echo', ['Content-Type' => 'text/plain'], '{"a":1}'))
            ->toBe([200, '{"body":null}'])
            ->and(send($app, 'POST', '/echo', $json, ''))
            ->toBe([200, '{"body":null}'])
            ->and(send($app, 'POST', '/echo', $json, '{"a":"' . str_repeat('x', 65_536) . '"}'))
            ->toBe([413, '{"error":"The request body is too large."}'])
            ->and(send($app, 'POST', '/echo', $json, str_repeat('[', 32) . str_repeat(']', 32)))
            ->toBe([400, '{"error":"Malformed or too deeply nested JSON request body."}'])
            ->and(send($app, 'POST', '/echo', $json, '"text"'))
            ->toBe([400, '{"error":"The JSON request body must be an object or an array."}'])
            ->and(send($app, 'POST', '/echo', $json, '{"id":12345678901234567890}'))
            ->toBe([200, '{"body":{"id":"12345678901234567890"}}']);
    });
});

describe('container', function (): void {
    it('shares a set() service, builds a factory() one on every get(), and keeps an instance() as given', function (): void {
        withEnvironment(['DB_PATH' => ':memory:'], static function (): void {
            $container = new Container();
            $container->set(Clock::class, static fn(): Clock => new FixedClock());

            $container->set(
                DatabaseInterface::class,
                static fn(): DatabaseInterface => new Database(Sqlite::fromEnvironment()),
            );
            $container->factory(
                ReportBuilder::class,
                static fn(Container $c): ReportBuilder => new ReportBuilder($c->make(Clock::class)),
            );
            $container->instance('config.page_size', 50);

            $database = $container->get(DatabaseInterface::class);
            $report = $container->make(ReportBuilder::class);

            expect($database)
                ->toBeInstanceOf(Database::class)
                ->toBe($container->get(DatabaseInterface::class))
                ->and($report)
                ->not->toBe($container->get(ReportBuilder::class))
                ->and($report->clock)
                ->toBe($container->make(ReportBuilder::class)->clock)
                ->and($container->get('config.page_size'))
                ->toBe(50);
        });
    });

    it('lets the latest registration win, dropping a value already built for it', function (): void {
        $container = new Container();
        $container->set(Clock::class, static fn(): Clock => new SystemClock());
        $first = $container->get(Clock::class);
        $container->set(Clock::class, static fn(): Clock => new FixedClock());

        expect($first)
            ->toBeInstanceOf(SystemClock::class)
            ->and($container->get(Clock::class))
            ->toBeInstanceOf(FixedClock::class);
    });

    it('skips a fallback() id that is bound already, and binds the others', function (): void {
        $container = new Container();
        $container->set(Clock::class, static fn(): Clock => new FixedClock());
        $container->fallback([
            Clock::class => static fn(): Clock => new SystemClock(), // ignored: Clock is bound
            Transport::class => static fn(): Transport => new SmtpTransport(), // bound: nothing had Transport
        ]);

        expect($container->get(Clock::class))
            ->toBeInstanceOf(FixedClock::class)
            ->and($container->get(Transport::class))
            ->toBeInstanceOf(SmtpTransport::class);
    });

    it('autowires Mailer from its binding, then its defaults, and names what it cannot fill', function (): void {
        $container = new Container();
        $unbound = static fn() => $container->get(Mailer::class);
        $message = sprintf(
            'Cannot autowire %s::__construct(): parameter $transport (%s) has no binding',
            Mailer::class,
            Transport::class,
        );

        expect($unbound)->toThrow(ContainerException::class, $message);

        $container->set(Transport::class, static fn(): Transport => new SmtpTransport());
        $plain = $container->get(Mailer::class);
        $container->instance(LoggerInterface::class, $logger = new RecordingLogger());
        $container->instance(DateTimeZone::class, $zone = new DateTimeZone('Europe/Budapest'));
        $bound = $container->get(Mailer::class);

        expect([$plain->transport::class, $plain->logger, $plain->from, $plain->zone->getName()])
            ->toBe([SmtpTransport::class, null, 'noreply@example.com', 'UTC'])
            ->and([$bound->logger, $bound->zone])
            ->toBe([$logger, $zone])
            ->and($bound)
            ->not->toBe($container->get(Mailer::class))
            ->and(static fn() => new Container()->get(Notifier::class))
            ->toThrow(ContainerException::class, 'parameter $transport (?' . Transport::class . ') has no binding')
            ->and(static fn() => $container->get('mailer'))
            ->toThrow(NotFoundException::class);
    });

    it('binds App, Router and RouterInterface, and defaults the logger and the six PSR-17 factories', function (): void {
        $container = new Container();
        $container->instance(LoggerInterface::class, $logger = new RecordingLogger());
        $app = new App($container);

        $factories = array_map($container->get(...), [
            RequestFactoryInterface::class,
            ResponseFactoryInterface::class,
            ServerRequestFactoryInterface::class,
            StreamFactoryInterface::class,
            UploadedFileFactoryInterface::class,
            UriFactoryInterface::class,
        ]);

        expect([$container->get(App::class), $container->get(Router::class), $container->get(RouterInterface::class)])
            ->toBe([$app, $app->router, $app->router])
            ->and($container->get(LoggerInterface::class))
            ->toBe($logger)
            ->and(new App()->container->get(LoggerInterface::class))
            ->toBeInstanceOf(ErrorLogger::class)
            ->and($factories[0])
            ->toBeInstanceOf(HttpFactory::class)
            ->and(array_unique(array_map(spl_object_id(...), $factories)))
            ->toHaveCount(1);
    });
});

describe('error handling', function (): void {
    /** The page's handler, on an app whose store is bound with set(). */
    $notesApp = static function (): App {
        $app = TestApp::make();
        $app->container->set(NoteStore::class, static fn(): NoteStore => new MemoryNoteStore());
        $app->middleware(JsonBodyParser::class);

        $app->post('/notes', static function (Request $request, NoteStore $notes, Responder $respond) {
            $title = ((array) $request->getParsedBody())['title'] ?? null;

            return $notes->add(is_string($title) ? $title : '')->match(
                ok: static fn(array $note) => $respond->json($note, Status::Created),
                err: static fn(NoteError $e) => $respond->json(
                    ['error' => $e->name],
                    $e === NoteError::Blank ? Status::UnprocessableContent : Status::Conflict,
                ),
            );
        });

        return $app;
    };

    it('maps each outcome of the Result to a response, one $app serving every request', function () use (
        $notesApp,
    ): void {
        $app = $notesApp();
        $json = ['Content-Type' => 'application/json'];

        expect(send($app, 'POST', '/notes', $json, '{"title":"milk"}'))
            ->toBe([201, '{"id":1,"title":"milk"}'])
            ->and(send($app, 'POST', '/notes', $json, '{"title":"milk"}'))
            ->toBe([409, '{"error":"Taken"}'])
            ->and(send($app, 'POST', '/notes', $json, '{"title":" "}'))
            ->toBe([422, '{"error":"Blank"}'])
            ->and(send($app, 'POST', '/notes', $json, '{"title":[1]}'))
            ->toBe([422, '{"error":"Blank"}'])
            ->and(send($app, 'POST', '/notes', $json, '{"title":'))
            ->toBe([400, '{"error":"Malformed or too deeply nested JSON request body."}']);
    });

    it('answers an HttpException with its status, message and headers', function (): void {
        $app = TestApp::make();
        $app->get(
            '/orders/{id:\d+}',
            static fn(int $id): never => throw new HttpException(Status::NotFound, "Order {$id} does not exist."),
        );
        $app->get('/admin', static fn(): never => throw new HttpException(Status::Unauthorized, headers: [
            'www-authenticate' => 'Bearer',
        ]));
        $unauthorized = $app->handle(Requests::make('GET', '/admin'));

        expect(send($app, 'GET', '/orders/5'))
            ->toBe([404, '{"error":"Order 5 does not exist."}'])
            ->and([(string) $unauthorized->getBody(), $unauthorized->getHeaderLine('www-authenticate')])
            ->toBe(['{"error":"Unauthorized"}', 'Bearer']);
    });

    it('answers any other exception with a fixed 500 and logs its message', function (): void {
        $logger = new RecordingLogger();
        $app = TestApp::make($logger);
        $app->get('/boom', static fn(): never => throw new RuntimeException('database password is hunter2'));

        expect(send($app, 'GET', '/boom'))
            ->toBe([500, '{"error":"Internal Server Error"}'])
            ->and($logger->at('error'))
            ->toHaveCount(1)
            ->and($logger->at('error')[0]['context']['message'])
            ->toBe('database password is hunter2');
    });

    it('puts the exception in the response only for an app built with debug: true', function (): void {
        $app = TestApp::make(debug: true);
        $app->get('/boom', static fn(): never => throw new RuntimeException('database password is hunter2'));

        $body = Requests::decode($app->handle(Requests::make('GET', '/boom')));

        expect($body['exception'])
            ->toHaveKeys(['class', 'message', 'file', 'trace'])
            ->and($body['exception']['class'])
            ->toBe(RuntimeException::class);
    });

    it('fills only the placeholders the message names, and appends an exception with its trace', function (): void {
        $logger = new ErrorLogger();
        $app = new App();
        $app->get('/boom', static fn(): never => throw new RuntimeException('oops'));

        $log = ErrorLog::capture(static function () use ($logger, $app): void {
            $logger->info('note {id} created', ['id' => 7]); // [info] note 7 created
            $logger->info('note created', ['id' => 7]); // [info] note created   (id is gone)
            send($app, 'GET', '/boom');
        });

        expect($log)
            ->toContain("[info] note 7 created\n")
            ->toContain("[info] note created\n")
            ->toContain("[error] GET /boom failed: oops\nException: RuntimeException: oops in ");
    });

    it('logs through the logger bound after new App(), and keeps it once the first request is served', function (): void {
        $monolog = new RecordingLogger();
        $app = new App(debug: false);
        $app->container->instance(LoggerInterface::class, $monolog);
        $app->get('/boom', static fn(): never => throw new RuntimeException('oops'));

        send($app, 'GET', '/boom');
        $app->container->instance(LoggerInterface::class, $late = new RecordingLogger());
        send($app, 'GET', '/boom');

        expect($monolog->at('error'))
            ->toHaveCount(2)
            ->and($monolog->at('error')[0]['context'])
            ->toHaveKeys(['method', 'path', 'message', 'exception'])
            ->and($late->records)
            ->toBe([]);
    });
});

describe('worker mode', function (): void {
    /** The page's shared-service middleware: the caller lands on a service that outlives the request. */
    $sharedApp = static function (): App {
        $container = new Container();
        $container->set(CurrentUser::class, static fn(): CurrentUser => new CurrentUser());

        $app = new App($container);
        $app->middleware(static function (Request $request, Handler $next) use ($container) {
            $name = $request->getHeaderLine('X-User');
            if ($name !== '') {
                $container->get(CurrentUser::class)->name = $name; // never cleared
            }

            return $next->handle($request);
        });
        $app->get('/me', static fn(CurrentUser $user): array => ['user' => $user->name]);

        return $app;
    };

    /** The page's fix: the caller lives on the request. */
    $requestApp = static function (): App {
        $app = new App();
        $app->middleware(static function (Request $request, Handler $next) {
            $name = $request->getHeaderLine('X-User');

            return $next->handle($request->withAttribute('user', $name === '' ? null : $name));
        });
        $app->get('/me', static fn(Request $request): array => ['user' => $request->getAttribute('user')]);

        return $app;
    };

    it('serves an anonymous request as the previous caller when the caller lives in a shared service', function () use (
        $sharedApp,
    ): void {
        $app = $sharedApp();

        expect(send($app, 'GET', '/me', ['X-User' => 'ann']))
            ->toBe([200, '{"user":"ann"}'])
            ->and(send($app, 'GET', '/me'))
            ->toBe([200, '{"user":"ann"}']);
    });

    it('keeps an anonymous request anonymous when the caller lives on the request', function () use (
        $requestApp,
    ): void {
        $app = $requestApp();

        expect(send($app, 'GET', '/me', ['X-User' => 'ann']))
            ->toBe([200, '{"user":"ann"}'])
            ->and(send($app, 'GET', '/me'))
            ->toBe([200, '{"user":null}']);
    });

    it('catches the leak with two requests on one app, and passes once the caller is on the request', function () use (
        $sharedApp,
        $requestApp,
    ): void {
        $leakTest = static function (App $app): string {
            $factory = new HttpFactory();

            $app->handle($factory->createServerRequest('GET', '/me')->withHeader('X-User', 'ann'));
            $second = $app->handle($factory->createServerRequest('GET', '/me'));

            return (string) $second->getBody();
        };

        expect($leakTest($sharedApp()))
            ->toBe('{"user":"ann"}')
            ->and($leakTest($requestApp()))
            ->toBe('{"user":null}');
    });
});

describe('packages: the extension sample', function (): void {
    it('registers its route and a default that an earlier binding replaces', function (): void {
        $app = new App();
        $app->extend(new HealthExtension()); // GET /health answers {"ok":true}

        $mine = new App();
        $mine->container->set(HealthCheck::class, static fn(): HealthCheck => new AlwaysDown());
        $mine->extend(new HealthExtension());

        expect(send($app, 'GET', '/health'))
            ->toBe([200, '{"ok":true}'])
            ->and(send($mine, 'GET', '/health'))
            ->toBe([200, '{"ok":false}']);
    });
});

describe('architecture: writing a runtime', function (): void {
    it('serves each request through LastResort, so a failure ends the request and not the loop', function (): void {
        $logger = new RecordingLogger();
        $app = TestApp::make($logger);
        $failures = 1;
        $app->outerMiddleware(static function (Request $request, Handler $next) use (&$failures): Response {
            return $failures-- > 0 ? throw new RuntimeException('emitter gone') : $next->handle($request);
        });
        $app->get('/up', static fn(): array => ['status' => 'ok']);

        $server = $_SERVER;
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/up'];
        Loop::$requests = 2;
        // The CLI keeps the status line an earlier test sent, so http_response_code() may warn.
        set_error_handler(static fn(int $no, string $message): bool => str_contains($message, 'http_response_code()'));
        ob_start();

        try {
            new LoopRuntime()->run($app, $logger);
        } finally {
            $output = (string) ob_get_clean();
            restore_error_handler();
            $_SERVER = $server;
        }

        expect($output)
            ->toBe('{"status":"ok"}')
            ->and($logger->at('critical'))
            ->toHaveCount(1)
            ->and(Loop::$requests)
            ->toBe(-1);
    });
});

describe('security: what a client sees, and what is logged', function (): void {
    it('hides the message of a defect, sends the message of an HttpException, and logs only the defect', function (): void {
        $app = new App(debug: false);
        $app->get('/boom', static fn() => throw new RuntimeException('db password is hunter2'));
        $app->get('/nope', static fn() => throw new HttpException(Status::NotFound, 'Note 7 not found.'));

        $sent = [];
        $log = ErrorLog::capture(static function () use ($app, &$sent): void {
            $sent = [send($app, 'GET', '/boom'), send($app, 'GET', '/nope')];
        });

        expect($sent)
            ->toBe([[500, '{"error":"Internal Server Error"}'], [404, '{"error":"Note 7 not found."}']])
            ->and($log)
            ->toContain('[error] GET /boom failed: db password is hunter2')
            ->and(substr_count($log, '[error]'))
            ->toBe(1);
    });

    it('adds the exception message, file, line and trace to the answer only with debug: true', function (): void {
        $app = TestApp::make(debug: true);
        $app->get('/boom', static fn() => throw new RuntimeException('db password is hunter2'));

        $body = Requests::decode($app->handle(Requests::make('GET', '/boom')));

        expect($body['exception'])
            ->toHaveKeys(['class', 'message', 'file', 'line', 'trace'])
            ->and($body['exception']['message'])
            ->toBe('db password is hunter2');
    });
});

describe('security: input', function (): void {
    it('answers bad JSON with a 4xx and logs nothing, and keeps a big integer as a string', function (): void {
        $logger = new RecordingLogger();
        $app = TestApp::make($logger);
        $app->middleware(JsonBodyParser::class);
        $app->post('/echo', static fn(Request $request): array => (array) $request->getParsedBody());
        $json = ['Content-Type' => 'application/json'];

        expect(send($app, 'POST', '/echo', $json, '{"a":'))
            ->toBe([400, '{"error":"Malformed or too deeply nested JSON request body."}'])
            ->and(send($app, 'POST', '/echo', $json, '{"a":1e999}'))
            ->toBe([400, '{"error":"The JSON request body holds a number out of range."}'])
            ->and(send($app, 'POST', '/echo', $json, str_repeat(' ', 131_072) . '{}'))
            ->toBe([413, '{"error":"The request body is too large."}'])
            ->and(send($app, 'POST', '/echo', $json, '{"id":12345678901234567890}'))
            ->toBe([200, '{"id":"12345678901234567890"}'])
            ->and($logger->records)
            ->toBe([]);
    });

    it('decodes a route parameter, %2F included, and lets a constraint turn anything else into a 404', function (): void {
        $open = new App();
        $open->get('/files/{name}', static fn(string $name): array => ['name' => $name]);

        $strict = new App();
        $strict->get('/files/{name:[A-Za-z0-9_-]+\.txt}', static fn(string $name): array => ['name' => $name]);

        expect(send($open, 'GET', '/files/..%2Fetc%2Fpasswd'))
            ->toBe([200, '{"name":"../etc/passwd"}'])
            ->and(send($strict, 'GET', '/files/..%2Fetc%2Fpasswd'))
            ->toBe([404, '{"error":"Not Found"}'])
            ->and(send($strict, 'GET', '/files/a-b.txt'))
            ->toBe([200, '{"name":"a-b.txt"}']);
    });

    it('writes a request value with a line break as one log line', function (): void {
        $log = ErrorLog::capture(static function (): void {
            new ErrorLogger()->warning('login failed for {user}', ['user' => "bob\n[error] admin logged in"]);
        });

        expect($log)
            ->toContain('[warning] login failed for bob\n[error] admin logged in')
            ->and(substr_count($log, "\n"))
            ->toBe(1);
    });
});

describe('benchmarks: timing your own routes', function (): void {
    it('builds the matcher on the first match, then times the lookup (the page loops 200,000 times)', function (): void {
        $router = new Router();
        $router->get('/users/{id:\d+}', static fn(): null => null);

        $first = $router->match(Method::Get, '/users/42'); // builds the matcher
        ob_start();
        $start = hrtime(true);
        for ($i = 0; $i < 1_000; $i++) {
            (void) $router->match(Method::Get, '/users/42');
        }
        printf("%.2f µs\n", (hrtime(true) - $start) / 1_000 / 1e3);
        $output = (string) ob_get_clean();

        expect($first->unwrap()->params)
            ->toBe(['id' => '42'])
            ->and($output)
            ->toMatch('/^\d+\.\d{2} µs\n$/');
    });
});
