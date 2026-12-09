<?php

declare(strict_types=1);

namespace Plumber\Tests\Feature\DocsExamples;

use NandorDudas\Result\Result;
use Plumber\App;
use Plumber\Container\Container;
use Plumber\Contract\ExtensionInterface;
use Plumber\Http\Enum\Method;
use Plumber\Http\Exception\HttpException;
use Plumber\Http\Responder;
use Plumber\Http\ServerRequestCreator;
use Plumber\Log\ErrorLogger;
use Plumber\Middleware\JsonBodyParser;
use Plumber\Routing\Error\MethodNotAllowed;
use Plumber\Routing\Error\RouteNotFound;
use Plumber\Routing\Router;
use Plumber\Routing\ValueObject\RouteMatch;
use Plumber\Tests\Support\ErrorLog;
use Plumber\Tests\Support\RecordingLogger;
use Plumber\Tests\Support\Requests;
use Plumber\Tests\Support\TestApp;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Stringable;

use function NandorDudas\Result\err;
use function NandorDudas\Result\ok;

// The samples of docs/guide/getting-started.md, docs/guide/architecture.md, docs/reference/security.md and
// docs/reference/benchmarks.md, with the output the pages print. Change a sample there and change it here.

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

final class CurrentUser
{
    public ?string $name = null;
}

final readonly class Health implements ExtensionInterface
{
    public function __construct(
        private string $version,
    ) {}

    #[\Override]
    public function register(App $app): void
    {
        $app->get('/health', fn(): array => ['status' => 'ok', 'version' => $this->version]);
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

describe('getting started: the first app', function (): void {
    it('answers the requests the page and the home page show', function (): void {
        $app = TestApp::make();
        $app->middleware(JsonBodyParser::class);
        $app->get('/up', static fn(): array => ['status' => 'ok']);
        $app->get('/hello/{name?}', static fn(string $name = 'world'): array => ['message' => "Hello, {$name}!"]);
        $app->get('/users/{id:\d+}', static fn(int $id): array => ['id' => $id]);
        $app->post('/echo', static fn(ServerRequestInterface $request): array => (array) $request->getParsedBody());

        $json = ['Content-Type' => 'application/json'];

        expect(send($app, 'GET', '/up'))
            ->toBe([200, '{"status":"ok"}'])
            ->and(send($app, 'GET', '/hello/you'))
            ->toBe([200, '{"message":"Hello, you!"}'])
            ->and(send($app, 'GET', '/hello'))
            ->toBe([200, '{"message":"Hello, world!"}'])
            ->and(send($app, 'POST', '/echo', $json, '{"a":1}'))
            ->toBe([200, '{"a":1}'])
            ->and(send($app, 'POST', '/echo', $json, '{"a":[1,2]}'))
            ->toBe([200, '{"a":[1,2]}'])
            ->and(send($app, 'POST', '/echo', $json, '{"a":'))
            ->toBe([400, '{"error":"Malformed or too deeply nested JSON request body."}'])
            ->and(send($app, 'GET', '/users/7'))
            ->toBe([200, '{"id":7}'])
            ->and(send($app, 'GET', '/users/abc'))
            ->toBe([404, '{"error":"Not Found"}'])
            ->and(send($app, 'DELETE', '/users/7'))
            ->toBe([405, '{"error":"Method Not Allowed"}'])
            ->and($app->handle(Requests::make('DELETE', '/users/7'))->getHeaderLine('Allow'))
            ->toBe('GET, HEAD');
    });
});

describe('getting started: what a handler returns', function (): void {
    it('maps return values and a cast path parameter to the documented responses', function (): void {
        $app = TestApp::make();
        $app->get('/users/{id}', static fn(int $id): array => ['id' => $id]);
        $app->get('/ping', static fn(): string => 'pong');
        $app->delete('/users/{id}', static fn(int $id): null => null);
        $app->post('/users', static fn(Responder $respond) => $respond->json(['id' => 7], 201, [
            'Location' => '/users/7',
        ]));

        expect(send($app, 'GET', '/users/7'))
            ->toBe([200, '{"id":7}'])
            ->and(send($app, 'GET', '/users/abc'))
            ->toBe([404, '{"error":"Not Found"}'])
            ->and(send($app, 'GET', '/users/042'))
            ->toBe([404, '{"error":"Not Found"}'])
            ->and(send($app, 'DELETE', '/users/7'))
            ->toBe([204, ''])
            ->and(send($app, 'PUT', '/users'))
            ->toBe([405, '{"error":"Method Not Allowed"}'])
            ->and($app->handle(Requests::make('PUT', '/users'))->getHeaderLine('Allow'))
            ->toBe('POST')
            ->and(send($app, 'GET', '/ping'))
            ->toBe([200, 'pong'])
            ->and(send($app, 'POST', '/users'))
            ->toBe([201, '{"id":7}'])
            ->and($app->handle(Requests::make('POST', '/users'))->getHeaderLine('Location'))
            ->toBe('/users/7');
    });
});

describe('getting started: errors', function (): void {
    it('answers an HttpException with its status and hides any other message', function (): void {
        $logger = new RecordingLogger();
        $app = TestApp::make($logger);
        $app->get(
            '/orders/{id:\d+}',
            static fn(int $id): never => throw new HttpException(404, "Order {$id} does not exist."),
        );
        $app->get('/boom', static fn(): never => throw new RuntimeException('database password is hunter2'));

        expect(send($app, 'GET', '/orders/5'))
            ->toBe([404, '{"error":"Order 5 does not exist."}'])
            ->and(send($app, 'GET', '/boom'))
            ->toBe([500, '{"error":"Internal Server Error"}'])
            ->and($logger->at('error'))
            ->toHaveCount(1)
            ->and($logger->at('error')[0]['context']['message'])
            ->toBe('database password is hunter2');
    });

    it('adds the exception class, message, file and trace to the response only in debug mode', function (): void {
        $app = TestApp::make(debug: true);
        $app->get('/boom', static fn(): never => throw new RuntimeException('database password is hunter2'));

        $response = $app->handle(Requests::make('GET', '/boom'));
        $body = Requests::decode($response);

        expect($response->getStatusCode())
            ->toBe(500)
            ->and($body['exception'])
            ->toHaveKeys(['class', 'message', 'file', 'trace'])
            ->and($body['exception']['class'])
            ->toBe(RuntimeException::class);
    });
});

describe('getting started: services and expected failures', function (): void {
    /** The sample's app: the sample routes `/notes` through a store bound with set(). */
    $notesApp = static function (): App {
        $container = new Container();
        $container->set(NoteStore::class, static fn(): NoteStore => new MemoryNoteStore());
        $container->instance(LoggerInterface::class, new RecordingLogger());

        $app = new App($container);
        $app->middleware(JsonBodyParser::class);

        $app->post('/notes', static function (ServerRequestInterface $request, NoteStore $notes, Responder $respond) {
            $title = ((array) $request->getParsedBody())['title'] ?? null;

            return $notes->add(is_string($title) ? $title : '')->match(
                ok: static fn(array $note) => $respond->json($note, 201),
                err: static fn(NoteError $e) => $respond->json(
                    ['error' => $e->name],
                    $e === NoteError::Blank ? 422 : 409,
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
            ->and(send($app, 'POST', '/notes', $json, '{"title":'))
            ->toBe([400, '{"error":"Malformed or too deeply nested JSON request body."}']);
    });

    it('treats a title that is not a string as blank instead of storing "Array"', function () use ($notesApp): void {
        $app = $notesApp();
        $json = ['Content-Type' => 'application/json'];

        expect(send($app, 'POST', '/notes', $json, '{"title":[1]}'))
            ->toBe([422, '{"error":"Blank"}'])
            ->and(send($app, 'POST', '/notes', $json, '{"title":5}'))
            ->toBe([422, '{"error":"Blank"}'])
            ->and(send($app, 'POST', '/notes', $json, '{}'))
            ->toBe([422, '{"error":"Blank"}']);
    });

    it('starts a store bound with set() empty again whenever the app boots, as it does per request under php -S', function () use (
        $notesApp,
    ): void {
        $json = ['Content-Type' => 'application/json'];

        expect(send($notesApp(), 'POST', '/notes', $json, '{"title":"milk"}'))
            ->toBe([201, '{"id":1,"title":"milk"}'])
            ->and(send($notesApp(), 'POST', '/notes', $json, '{"title":"milk"}'))
            ->toBe([201, '{"id":1,"title":"milk"}']);
    });
});

describe('getting started: the worker-mode pitfall', function (): void {
    it('serves an anonymous request as the previous caller when the caller lives in a shared service', function (): void {
        $container = new Container();
        $container->set(CurrentUser::class, static fn(): CurrentUser => new CurrentUser());

        $app = new App($container);
        $app->middleware(static function (ServerRequestInterface $request, RequestHandlerInterface $next) use (
            $container,
        ) {
            $name = $request->getHeaderLine('X-User');
            if ($name !== '') {
                $container->get(CurrentUser::class)->name = $name; // never cleared
            }

            return $next->handle($request);
        });
        $app->get('/me', static fn(CurrentUser $user): array => ['user' => $user->name]);

        expect(send($app, 'GET', '/me', ['X-User' => 'ann']))
            ->toBe([200, '{"user":"ann"}'])
            ->and(send($app, 'GET', '/me'))
            ->toBe([200, '{"user":"ann"}']);
    });

    it('keeps the caller on the request instead, so an anonymous request stays anonymous', function (): void {
        $app = new App();
        $app->middleware(static function (ServerRequestInterface $request, RequestHandlerInterface $next) {
            $name = $request->getHeaderLine('X-User');

            return $next->handle($request->withAttribute('user', $name === '' ? null : $name));
        });
        $app->get('/me', static fn(ServerRequestInterface $request): array => [
            'user' => $request->getAttribute('user'),
        ]);

        expect(send($app, 'GET', '/me', ['X-User' => 'ann']))
            ->toBe([200, '{"user":"ann"}'])
            ->and(send($app, 'GET', '/me'))
            ->toBe([200, '{"user":null}']);
    });
});

describe('architecture: where your middleware sits', function (): void {
    it('shows a global middleware no route, a route middleware the match, and skips both for a 404', function (): void {
        $app = new App();
        $trace = static fn(string $name) => static function (
            ServerRequestInterface $request,
            RequestHandlerInterface $next,
        ) use ($name) {
            $route = $request->getAttribute(RouteMatch::class)?->route->name ?? 'no route yet';
            error_log("{$name} sees {$route}");

            return $next->handle($request)->withHeader("X-{$name}", 'yes');
        };
        $app->middleware($trace('Global'));
        $app
            ->get('/hello', static fn(): array => ['hello' => 'world'])
            ->name('hello')
            ->middleware($trace('Route'));

        $hello = null;
        $helloLog = ErrorLog::capture(static function () use ($app, &$hello): void {
            $hello = $app->handle(Requests::make('GET', '/hello'));
        });
        $missing = null;
        $missingLog = ErrorLog::capture(static function () use ($app, &$missing): void {
            $missing = $app->handle(Requests::make('GET', '/missing'));
        });

        expect($hello->getStatusCode())
            ->toBe(200)
            ->and($hello->getHeaderLine('X-Route'))
            ->toBe('yes')
            ->and($hello->getHeaderLine('X-Global'))
            ->toBe('yes')
            ->and($helloLog)
            ->toContain('Global sees no route yet')
            ->and($helloLog)
            ->toContain('Route sees hello')
            ->and($missing->getStatusCode())
            ->toBe(404)
            ->and($missing->hasHeader('X-Global'))
            ->toBeFalse()
            ->and($missingLog)
            ->toContain('Global sees no route yet')
            ->and($missingLog)
            ->not->toContain('Route sees');
    });
});

describe('architecture: the defaults the app registers', function (): void {
    it('uses a logger bound after new App() for the whole pipeline', function (): void {
        $app = new App();
        $app->container->instance(LoggerInterface::class, new class(new ErrorLogger()) extends AbstractLogger {
            public function __construct(
                private readonly LoggerInterface $inner,
            ) {}

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->inner->log($level, "[my-api] {$message}", $context);
            }
        });
        $app->get('/boom', static fn() => throw new RuntimeException('oops'));

        $sent = null;
        $log = ErrorLog::capture(static function () use ($app, &$sent): void {
            $sent = send($app, 'GET', '/boom');
        });

        expect($sent)
            ->toBe([500, '{"error":"Internal Server Error"}'])
            ->and($log)
            ->toContain("[error] [my-api] GET /boom failed: oops\nException: RuntimeException: oops");
    });

    it('passes the method, path and message as log context, and the exception as exception', function (): void {
        $logger = new RecordingLogger();
        $app = TestApp::make($logger);
        $app->get('/boom', static fn() => throw new RuntimeException('oops'));

        send($app, 'GET', '/boom');

        expect($logger->at('error')[0]['context'])
            ->toHaveKeys(['method', 'path', 'message', 'exception'])
            ->and($logger->at('error')[0]['context']['exception'])
            ->toBeInstanceOf(RuntimeException::class);
    });
});

describe('architecture: extensions and what is built once', function (): void {
    it('registers an extension\'s routes through extend()', function (): void {
        $app = new App();
        $app->extend(new Health('1.2.0'));

        expect(send($app, 'GET', '/health'))->toBe([200, '{"status":"ok","version":"1.2.0"}']);
    });

    it('adds a route on every request when a middleware calls $app->get()', function (): void {
        $app = new App();
        $app->get('/up', static fn(): array => ['status' => 'ok']);
        $app->middleware(static function (ServerRequestInterface $request, RequestHandlerInterface $next) use ($app) {
            $app->get('/seen/' . count($app->router->routes), static fn(): null => null);

            return $next->handle($request);
        });

        foreach (range(1, 3) as $_) {
            send($app, 'GET', '/up');
        }

        expect($app->router->routes)->toHaveCount(4);
    });
});

describe('security: what a client sees, and what is logged', function (): void {
    it('hides the message of a defect, sends the message of an HttpException, and logs only the defect', function (): void {
        $app = new App(debug: false);
        $app->get('/boom', static function (): never {
            throw new RuntimeException('db password is hunter2');
        });
        $app->get('/nope', static function (): never {
            throw new HttpException(404, 'Note 7 not found.');
        });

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
        $app->get('/boom', static function (): never {
            throw new RuntimeException('db password is hunter2');
        });

        $body = Requests::decode($app->handle(Requests::make('GET', '/boom')));

        expect($body['exception'])
            ->toHaveKeys(['class', 'message', 'file', 'line', 'trace'])
            ->and($body['exception']['message'])
            ->toBe('db password is hunter2');
    });
});

describe('security: the input examples', function (): void {
    it('answers bad JSON with a 4xx and logs nothing, and keeps a big integer as a string', function (): void {
        $logger = new RecordingLogger();
        $app = TestApp::make($logger);
        $app->middleware(JsonBodyParser::class);
        $app->post('/echo', static fn(ServerRequestInterface $request): array => (array) $request->getParsedBody());
        $json = ['Content-Type' => 'application/json'];

        expect(send($app, 'POST', '/echo', $json, '{"a":'))
            ->toBe([400, '{"error":"Malformed or too deeply nested JSON request body."}'])
            ->and(send($app, 'POST', '/echo', $json, '{"a":1e999}'))
            ->toBe([400, '{"error":"The JSON request body holds a number out of range."}'])
            ->and(send($app, 'POST', '/echo', $json, str_repeat(' ', 1_048_576) . '{}'))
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

    it('answers a method it does not know with 501, and a known path with another method with 405 and Allow', function (): void {
        $app = new App();
        $app->get('/files/{name}', static fn(string $name): array => ['name' => $name]);

        expect(send($app, 'PURGE', '/files/x'))
            ->toBe([501, '{"error":"Not Implemented"}'])
            ->and(send($app, 'POST', '/files/x'))
            ->toBe([405, '{"error":"Method Not Allowed"}'])
            ->and($app->handle(Requests::make('POST', '/files/x'))->getHeaderLine('Allow'))
            ->toBe('GET, HEAD');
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

describe('benchmarks: the samples', function (): void {
    it('times three lookups that are a hit, a 404 and a 405', function (): void {
        $router = new Router();
        $router->get('/users', static fn(): null => null);
        $router->get('/users/{id:\d+}', static fn(): null => null);
        $router->post('/users', static fn(): null => null);

        expect($router->match(Method::Get, '/users/42')->isOk())
            ->toBeTrue()
            ->and($router->match(Method::Get, '/nope')->unwrapErr())
            ->toBeInstanceOf(RouteNotFound::class)
            ->and($router->match(Method::Delete, '/users')->unwrapErr())
            ->toBeInstanceOf(MethodNotAllowed::class);
    });

    it('builds the request from the $_SERVER the profiling sample sets, and the app answers it', function (): void {
        $before = $_SERVER;
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/hello', 'HTTP_HOST' => 'localhost'];
        try {
            $request = new ServerRequestCreator()->fromGlobals();
        } finally {
            $_SERVER = $before;
        }
        $app = new App();
        $app->get('/hello', static fn(): array => ['message' => 'Hello, world!']);

        $response = $app->handle($request);

        expect([$response->getStatusCode(), (string) $response->getBody()])->toBe([200, '{"message":"Hello, world!"}']);
    });
});
