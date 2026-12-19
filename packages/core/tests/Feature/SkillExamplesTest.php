<?php

declare(strict_types=1);

namespace Plumber\Tests\Feature\SkillExamples;

use DateTimeImmutable;
use Plumber\Result\Result;
use Plumber\App;
use Plumber\Container\Container;
use Plumber\Contract\ExtensionInterface;
use Plumber\Http\Enum\Method;
use Plumber\Http\Enum\Status;
use Plumber\Http\Exception\HttpException;
use Plumber\Http\Factory\HttpFactory;
use Plumber\Http\Responder;
use Plumber\Middleware\JsonBodyParser;
use Plumber\Routing\Attribute\Route;
use Plumber\Routing\Contract\RouterInterface;
use Plumber\Routing\Router;
use Plumber\Tests\Support\RecordingLogger;
use Plumber\Tests\Support\Requests;
use Plumber\Tests\Support\TestApp;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

use function Plumber\Result\err;
use function Plumber\Result\ok;

// The samples of packages/core/skills/plumber-php (SKILL.md and references/api.md), with the answers they print.
// Change a sample there and change it here.

final readonly class User implements \JsonSerializable
{
    public function __construct(
        public int $id,
        public string $name,
        public string $email,
    ) {}

    /** @return array{id: int, name: string} */
    #[\Override]
    public function jsonSerialize(): array
    {
        return ['id' => $this->id, 'name' => $this->name];
    }
}

final readonly class UserNotFound
{
    public function __construct(
        public int $id,
    ) {}
}

final readonly class EmailTaken {}

final readonly class InvalidInput
{
    /** @param list<string> $errors */
    public function __construct(
        public array $errors,
    ) {}
}

final readonly class NewUser
{
    private function __construct(
        public string $name,
        public string $email,
    ) {}

    /**
     * @param array<array-key, mixed> $input
     *
     * @return Result<self, InvalidInput>
     */
    public static function fromInput(array $input): Result
    {
        $name = $input['name'] ?? null;
        $email = $input['email'] ?? null;

        return is_string($name) && $name !== '' && is_string($email) && $email !== ''
            ? ok(new self($name, $email))
            : err(new InvalidInput(['name and email are required.']));
    }
}

interface UserRepositoryInterface
{
    /** @return Result<User, UserNotFound> */
    public function find(int $id): Result;

    /** @return Result<User, EmailTaken> */
    public function add(NewUser $user): Result;
}

final class InMemoryUserRepository implements UserRepositoryInterface
{
    /** @var array<int, User> */
    private array $users = [];

    #[\Override]
    public function find(int $id): Result
    {
        return isset($this->users[$id]) ? ok($this->users[$id]) : err(new UserNotFound($id));
    }

    #[\Override]
    public function add(NewUser $new): Result
    {
        foreach ($this->users as $user) {
            if ($user->email === $new->email) {
                return err(new EmailTaken());
            }
        }

        $id = count($this->users) + 1;

        return ok($this->users[$id] = new User($id, $new->name, $new->email));
    }
}

final readonly class RegisterUser
{
    public function __construct(
        private UserRepositoryInterface $users,
    ) {}

    /** @return Result<User, EmailTaken> */
    public function __invoke(NewUser $user): Result
    {
        return $this->users->add($user);
    }
}

// SKILL.md, "A controller with a Result and its error path": the class as printed.
final readonly class UserController
{
    public function __construct(
        private UserRepositoryInterface $users,
        private Responder $respond,
        private RouterInterface $router,
    ) {}

    #[Route(Method::Get, '/users/{id:\d+}', name: 'users.show')]
    public function show(int $id): ResponseInterface
    {
        return $this->users
            ->find($id)
            ->match(
                ok: fn(User $user) => $this->respond->json($user),
                err: fn(UserNotFound $e) => $this->respond->json(['error' => "User {$e->id} not found."], Status::NotFound),
            );
    }

    #[Route(Method::Post, '/users', name: 'users.store')]
    public function store(ServerRequestInterface $request, RegisterUser $register): ResponseInterface
    {
        return NewUser::fromInput((array) $request->getParsedBody())->andThen($register)->match(
            ok: fn(User $user) => $this->respond->json($user, Status::Created, [
                'location' => $this->router->url('users.show', ['id' => $user->id]),
            ]),
            err: fn(InvalidInput|EmailTaken $e) => match (true) {
                $e instanceof InvalidInput => $this->respond->json(['errors' => $e->errors], Status::UnprocessableContent),
                $e instanceof EmailTaken => $this->respond->json(['error' => 'Already registered.'], Status::Conflict),
            },
        );
    }
}

// SKILL.md, "Middleware": the class as printed.
final readonly class RequireApiKey implements MiddlewareInterface
{
    public function __construct(
        #[\SensitiveParameter]
        private string $apiKey,
    ) {}

    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if ($this->apiKey === '' || !hash_equals($this->apiKey, $request->getHeaderLine('x-api-key'))) {
            throw new HttpException(Status::Unauthorized, 'Missing or wrong API key.');
        }

        return $handler->handle($request);
    }
}

interface ClockInterface
{
    public function now(): DateTimeImmutable;
}

final readonly class FixedClock implements ClockInterface
{
    #[\Override]
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-01-02T03:04:05+00:00');
    }
}

enum Color: string
{
    case Red = 'red';
    case Blue = 'blue';
}

/** SKILL.md, "A whole app", as bootstrap.php returns it (the API key group is the Middleware section's). */
function skillApp(string $apiKey = 'secret'): App
{
    $container = new Container();
    $container->set(
        UserRepositoryInterface::class,
        static fn(): UserRepositoryInterface => new InMemoryUserRepository(),
    );
    $container->set(RequireApiKey::class, static fn(): RequireApiKey => new RequireApiKey($apiKey));
    $container->instance(LoggerInterface::class, new RecordingLogger());

    $app = new App($container, debug: false);

    $app->middleware(JsonBodyParser::class);
    $app->controllers(UserController::class);
    $app->get('/up', static fn(): array => ['status' => 'ok']);
    $app->group(
        '/admin',
        static function (Router $routes): void {
            $routes->get('/stats', static fn(): array => ['users' => 1]);
        },
        middleware: [RequireApiKey::class],
    );

    return $app;
}

/**
 * @param array<string, string> $headers
 *
 * @return array{int, string}
 */
function answer(App $app, string $method, string $uri, array $headers = [], ?string $body = null): array
{
    return reply($app, Requests::make($method, $uri, $headers, $body));
}

/** @return array{int, string} */
function reply(App $app, ServerRequestInterface $request): array
{
    $response = $app->handle($request);

    return [$response->getStatusCode(), (string) $response->getBody()];
}

describe('plumber-php skill: a whole app and its controller', function (): void {
    it('answers the routes of the sample app, and what the controller maps from each Result', function (): void {
        $app = skillApp();
        $json = ['Content-Type' => 'application/json'];

        expect(answer($app, 'GET', '/up'))
            ->toBe([200, '{"status":"ok"}'])
            ->and(answer($app, 'POST', '/users', $json, '{"name":"Ada","email":"ada@example.com"}'))
            ->toBe([201, '{"id":1,"name":"Ada"}'])
            ->and(answer($app, 'GET', '/users/1'))
            ->toBe([200, '{"id":1,"name":"Ada"}'])
            ->and(answer($app, 'GET', '/users/9'))
            ->toBe([404, '{"error":"User 9 not found."}'])
            ->and(answer($app, 'GET', '/users/abc'))
            ->toBe([404, '{"error":"Not Found"}'])
            ->and(answer($app, 'POST', '/users', $json, '{"name":"Ada","email":"ada@example.com"}'))
            ->toBe([409, '{"error":"Already registered."}'])
            ->and(answer($app, 'POST', '/users', $json, '{}'))
            ->toBe([422, '{"errors":["name and email are required."]}'])
            ->and(answer($app, 'POST', '/users', $json, '{"name":'))
            ->toBe([400, '{"error":"Malformed or too deeply nested JSON request body."}']);
    });

    it('sets the Location header of a created user, and answers 405 with Allow for another method', function (): void {
        $app = skillApp();
        $created = $app->handle(Requests::json('POST', '/users', ['name' => 'Ada', 'email' => 'ada@example.com']));
        $refused = $app->handle(Requests::make('DELETE', '/users/1'));

        expect($created->getHeaderLine('Location'))
            ->toBe('/users/1')
            ->and($refused->getStatusCode())
            ->toBe(405)
            ->and($refused->getHeaderLine('Allow'))
            ->toBe('GET, HEAD');
    });

    it('reads an empty array when a JSON body arrives without JsonBodyParser', function (): void {
        $container = new Container();
        $container->set(
            UserRepositoryInterface::class,
            static fn(): UserRepositoryInterface => new InMemoryUserRepository(),
        );
        $app = new App($container);
        $app->controllers(UserController::class);

        expect(answer($app, 'POST', '/users', ['Content-Type' => 'application/json'], '{"name":"Ada","email":"a@b.c"}'))
            ->toBe([422, '{"errors":["name and email are required."]}']);
    });
});

describe('plumber-php skill: reading the query string', function (): void {
    it('validates limit and after as the sample does', function (): void {
        $app = TestApp::make();
        $app->get('/users', static function (ServerRequestInterface $request): array {
            $query = $request->getQueryParams();
            $limit = filter_var($query['limit'] ?? 20, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1, 'max_range' => 100],
            ]);

            if ($limit === false) {
                throw new HttpException(Status::UnprocessableContent, 'limit must be an integer from 1 to 100.');
            }

            return ['limit' => $limit, 'after' => (int) ($query['after'] ?? 0)];
        });
        $get = static fn(array $query): array => reply($app, Requests::make('GET', '/users')->withQueryParams($query));

        expect($get(['limit' => '5', 'after' => '10']))
            ->toBe([200, '{"limit":5,"after":10}'])
            ->and($get([]))
            ->toBe([200, '{"limit":20,"after":0}'])
            ->and($get(['limit' => '500']))
            ->toBe([422, '{"error":"limit must be an integer from 1 to 100."}'])
            ->and($get(['limit' => ['1']]))
            ->toBe([422, '{"error":"limit must be an integer from 1 to 100."}'])
            // createServerRequest() leaves the query of the URI unread: the sample's gotcha.
            ->and(Requests::make('GET', '/users?limit=5')->getQueryParams())
            ->toBe([]);
    });
});

describe('plumber-php skill: middleware', function (): void {
    it('guards the admin group with the API key, and refuses everything when the key is empty', function (): void {
        $guarded = skillApp('secret');
        $unconfigured = skillApp('');

        expect(answer($guarded, 'GET', '/admin/stats'))
            ->toBe([401, '{"error":"Missing or wrong API key."}'])
            ->and(answer($guarded, 'GET', '/admin/stats', ['x-api-key' => 'wrong']))
            ->toBe([401, '{"error":"Missing or wrong API key."}'])
            ->and(answer($guarded, 'GET', '/admin/stats', ['x-api-key' => 'secret']))
            ->toBe([200, '{"users":1}'])
            ->and(answer($unconfigured, 'GET', '/admin/stats'))
            ->toBe([401, '{"error":"Missing or wrong API key."}'])
            ->and(answer($unconfigured, 'GET', '/admin/stats', ['x-api-key' => '']))
            ->toBe([401, '{"error":"Missing or wrong API key."}'])
            ->and(answer($guarded, 'GET', '/up'))
            ->toBe([200, '{"status":"ok"}']);
    });
});

describe('plumber-php skill: test an endpoint', function (): void {
    it('creates a user through $app->handle()', function (): void {
        $app = skillApp();
        $factory = new HttpFactory();
        $request = $factory
            ->createServerRequest('POST', '/users')
            ->withHeader('Content-Type', 'application/json')
            ->withBody($factory->createStream('{"name":"Ada","email":"ada@example.com"}'));

        $response = $app->handle($request);

        expect($response->getStatusCode())
            ->toBe(201)
            ->and($response->getHeaderLine('Location'))
            ->toBe('/users/1');
    });

    it('swaps a service with $app->container->set() before the first request', function (): void {
        $app = skillApp();
        $app->container->set(
            UserRepositoryInterface::class,
            static fn(): UserRepositoryInterface => new InMemoryUserRepository(),
        );

        $response = $app->handle(new HttpFactory()->createServerRequest('GET', '/users/9'));

        expect($response->getStatusCode())
            ->toBe(404)
            ->and((string) $response->getBody())
            ->toBe('{"error":"User 9 not found."}');
    });
});

describe('plumber-php api.md: the samples', function (): void {
    it('casts route parameters by declared type, as the handler arguments table says', function (): void {
        $app = TestApp::make();
        $app->get('/n/{n}', static fn(int $n): array => ['n' => $n]);
        $app->get('/c/{color}', static fn(Color $color): array => ['c' => $color]);
        $app->get('/posts/{slug?}', static fn(?string $slug = null): array => ['slug' => $slug]);

        expect(answer($app, 'GET', '/n/42'))
            ->toBe([200, '{"n":42}'])
            ->and(answer($app, 'GET', '/n/042')[0])
            ->toBe(404)
            ->and(answer($app, 'GET', '/n/+42')[0])
            ->toBe(404)
            ->and(answer($app, 'GET', '/n/abc')[0])
            ->toBe(404)
            ->and(answer($app, 'GET', '/c/red'))
            ->toBe([200, '{"c":"red"}'])
            ->and(answer($app, 'GET', '/c/green')[0])
            ->toBe(404)
            ->and(answer($app, 'GET', '/posts'))
            ->toBe([200, '{"slug":null}'])
            ->and(answer($app, 'GET', '/posts/hello'))
            ->toBe([200, '{"slug":"hello"}']);
    });

    it('answers a 500 for a parameter that no route parameter, class or default can fill', function (): void {
        $app = TestApp::make();
        $app->get('/h/{id}', static fn(string $name): string => $name);

        expect(answer($app, 'GET', '/h/1'))->toBe([500, '{"error":"Internal Server Error"}']);
    });

    it('builds the responses of the Responder sample', function (): void {
        $app = TestApp::make();
        $app->get('/json', static fn(Responder $respond) => $respond->json(['a' => 1.0, 'u' => 'é/x'], Status::Created, [
            'Location' => '/x',
        ]));
        $app->get('/redirect', static fn(Responder $respond) => $respond->redirect('/api/ping', Status::MovedPermanently));
        $app->get('/text', static fn(Responder $respond) => $respond->text('gone', Status::Gone));

        $redirect = $app->handle(Requests::make('GET', '/redirect'));

        expect(answer($app, 'GET', '/json'))
            ->toBe([201, '{"a":1.0,"u":"é/x"}'])
            ->and($redirect->getStatusCode())
            ->toBe(301)
            ->and($redirect->getHeaderLine('Location'))
            ->toBe('/api/ping')
            ->and(answer($app, 'GET', '/text'))
            ->toBe([410, 'gone']);
    });

    it('nests groups and registers a chosen set of methods', function (): void {
        $app = TestApp::make();
        $handler = static fn(): string => 'ok';
        $app->map([Method::Get, Method::Post], '/things', $handler);
        $app->group('/api', static function (Router $api) use ($handler): void {
            $api->get('/ping', $handler);
            $api->group('/v1', static function (Router $v1) use ($handler): void {
                $v1->get('/things', $handler);
            });
        });

        expect(answer($app, 'POST', '/things')[0])
            ->toBe(200)
            ->and(answer($app, 'GET', '/api/ping')[0])
            ->toBe(200)
            ->and(answer($app, 'GET', '/api/v1/things')[0])
            ->toBe(200);
    });

    it('adds a header from a closure middleware', function (): void {
        $app = TestApp::make();
        $app->middleware(
            static fn(ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface => $next
                ->handle($request)
                ->withHeader('X-Powered-By', 'plumber'),
        );
        $app->get('/up', static fn(): array => ['status' => 'ok']);

        expect($app->handle(Requests::make('GET', '/up'))->getHeaderLine('X-Powered-By'))->toBe('plumber');
    });

    it('shares a set() service and builds a class that nobody bound anew for every get()', function (): void {
        $container = new Container();
        $container->set(
            UserRepositoryInterface::class,
            static fn(): UserRepositoryInterface => new InMemoryUserRepository(),
        );

        expect($container->get(UserRepositoryInterface::class))
            ->toBe($container->get(UserRepositoryInterface::class))
            ->and($container->get(RegisterUser::class))
            ->toBeInstanceOf(RegisterUser::class)
            ->and($container->get(RegisterUser::class))
            ->not->toBe($container->get(RegisterUser::class));
    });

    it('logs an HttpException only from status 500 up, and only when it wraps a cause', function (): void {
        $logger = new RecordingLogger();
        $app = TestApp::make($logger);
        $app->get('/gone', static fn() => throw new HttpException(Status::NotFound, 'gone', previous: new RuntimeException('cause')));
        $app->get('/down', static fn() => throw new HttpException(Status::ServiceUnavailable, 'down', previous: new RuntimeException('cause')));
        $app->get('/busy', static fn() => throw new HttpException(Status::ServiceUnavailable, 'busy'));

        expect(answer($app, 'GET', '/gone')[0])
            ->toBe(404)
            ->and(answer($app, 'GET', '/busy')[0])
            ->toBe(503)
            ->and($logger->at('error'))
            ->toHaveCount(0)
            ->and(answer($app, 'GET', '/down')[0])
            ->toBe(503)
            ->and($logger->at('error'))
            ->toHaveCount(1);
    });

    it('registers an extension that binds a service and a route', function (): void {
        $extension = new class implements ExtensionInterface {
            #[\Override]
            public function register(App $app): void
            {
                $app->container->set(ClockInterface::class, static fn(): ClockInterface => new FixedClock());
                $app->get('/time', static fn(ClockInterface $clock): array => [
                    'now' => $clock->now()->format(DATE_ATOM),
                ]);
            }
        };
        $app = TestApp::make();
        $app->extend($extension);

        expect(answer($app, 'GET', '/time'))->toBe([200, '{"now":"2026-01-02T03:04:05+00:00"}']);
    });
});
