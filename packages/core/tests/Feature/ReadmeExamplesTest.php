<?php

declare(strict_types=1);

namespace Plumber\Tests\Feature\ReadmeExamples;

use Plumber\Result\Result;
use Plumber\App;
use Plumber\Container\Container;
use Plumber\Http\Enum\Status;
use Plumber\Http\Exception\HttpException;
use Plumber\Http\Factory\HttpFactory;
use Plumber\Http\Responder;
use Plumber\Middleware\JsonBodyParser;
use Plumber\Tests\Support\Requests;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

use function Plumber\Result\err;
use function Plumber\Result\ok;

// The samples of README.md and packages/core/README.md, with the output those pages print. The classes below are
// the README's, verbatim. Change a sample there and change it here.

enum NoteError
{
    case Blank;
    case Taken;
}

interface NoteStoreInterface
{
    /** @return Result<string, NoteError> */
    public function add(string $title): Result;
}

final class MemoryNoteStore implements NoteStoreInterface // demo only: a real store writes to a database
{
    /** @var array<string, true> */
    private array $titles = [];

    public function add(string $title): Result
    {
        if ($title === '') {
            return err(NoteError::Blank);
        }

        if (isset($this->titles[$title])) {
            return err(NoteError::Taken);
        }

        $this->titles[$title] = true;

        return ok($title);
    }
}

final readonly class NoteController
{
    public function __construct(
        private NoteStoreInterface $notes,
        private Responder $respond,
    ) {}

    public function store(ServerRequestInterface $request): ResponseInterface
    {
        $input = $request->getParsedBody();
        $title = is_array($input) && is_string($input['title'] ?? null) ? trim($input['title']) : '';

        return $this->notes->add($title)->match(
            ok: fn(string $title) => $this->respond->json(['title' => $title], Status::Created),
            err: fn(NoteError $e) => $this->respond->json(
                ['error' => $e->name],
                $e === NoteError::Blank ? Status::UnprocessableContent : Status::Conflict,
            ),
        );
    }
}

final class CurrentUser
{
    public ?string $id = null;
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

describe('README: a first app', function (): void {
    it('answers the requests the pages show', function (): void {
        $app = new App();

        $app->middleware(JsonBodyParser::class);
        $app->get('/hello/{name?}', static fn(string $name = 'world'): array => ['message' => "Hello, {$name}!"]);

        $orders = [1 => ['id' => 1, 'item' => 'tea']];
        $app->get('/orders/{id:\d+}', static fn(int $id): array => $orders[$id]
            ?? throw new HttpException(Status::NotFound, "Order {$id} does not exist."));
        $app->post('/echo', static fn(ServerRequestInterface $request): array => (array) $request->getParsedBody());

        expect(send($app, 'GET', '/hello/ada'))
            ->toBe([200, '{"message":"Hello, ada!"}'])
            ->and(send($app, 'GET', '/orders/1'))
            ->toBe([200, '{"id":1,"item":"tea"}'])
            ->and(send($app, 'GET', '/orders/2'))
            ->toBe([404, '{"error":"Order 2 does not exist."}'])
            ->and(send($app, 'GET', '/orders/x'))
            ->toBe([404, '{"error":"Not Found"}'])
            ->and(send($app, 'DELETE', '/hello'))
            ->toBe([405, '{"error":"Method Not Allowed"}'])
            ->and($app->handle(Requests::make('DELETE', '/hello'))->getHeaderLine('Allow'))
            ->toBe('GET, HEAD')
            ->and(send($app, 'POST', '/echo', ['Content-Type' => 'application/json'], '{"a":1}'))
            ->toBe([200, '{"a":1}']);
    });

    it('adds the exception to every error response, not only a 500, when debug is on', function (): void {
        $app = new App(debug: true);

        $body = Requests::decode($app->handle(Requests::make('GET', '/missing')));

        expect($body)->toHaveKeys(['error', 'exception'])
            ->and($body['exception'])->toHaveKeys(['class', 'message', 'trace']);
    });
});

describe('README: expected failures are values', function (): void {
    it('prints the three answers the page shows, one $app serving every request', function (): void {
        $container = new Container();
        $container->set(NoteStoreInterface::class, static fn(): NoteStoreInterface => new MemoryNoteStore());

        $app = new App($container);
        $app->middleware(JsonBodyParser::class);
        $app->post('/notes', [NoteController::class, 'store']);

        ob_start();
        $factory = new HttpFactory();

        foreach (['{"title":"milk"}', '{"title":"milk"}', '{"title":" "}'] as $json) {
            $response = $app->handle(
                $factory->createServerRequest('POST', '/notes')
                    ->withHeader('Content-Type', 'application/json')
                    ->withBody($factory->createStream($json)),
            );

            echo $response->getStatusCode(), ' ', $response->getBody(), "\n";
        }

        expect(ob_get_clean())->toBe(<<<'TEXT'
            201 {"title":"milk"}
            409 {"error":"Taken"}
            422 {"error":"Blank"}

            TEXT);
    });
});

describe('README: the worker-mode pitfall', function (): void {
    it('answers the previous user to an anonymous request when the user lives in a shared service', function (): void {
        $app = new App();
        $container = $app->container;
        $container->set(CurrentUser::class, static fn(): CurrentUser => new CurrentUser());
        $app->middleware(static function (ServerRequestInterface $request, RequestHandlerInterface $next) use (
            $container,
        ) {
            $token = $request->getHeaderLine('Authorization');
            if ($token !== '') {
                $container->get(CurrentUser::class)->id = $token;
            }

            return $next->handle($request);
        });
        $app->get('/me', static fn(CurrentUser $user): array => ['user' => $user->id]);

        expect(send($app, 'GET', '/me', ['Authorization' => 'ada']))
            ->toBe([200, '{"user":"ada"}'])
            ->and(send($app, 'GET', '/me'))
            ->toBe([200, '{"user":"ada"}']);
    });

    it('keeps the user on the request, so an anonymous request stays anonymous', function (): void {
        $app = new App();
        $app->middleware(static function (ServerRequestInterface $request, RequestHandlerInterface $next) {
            $token = $request->getHeaderLine('Authorization');

            return $next->handle($token === '' ? $request : $request->withAttribute('user', $token));
        });
        $app->get('/me', static fn(ServerRequestInterface $request): array => [
            'user' => $request->getAttribute('user'),
        ]);

        expect(send($app, 'GET', '/me', ['Authorization' => 'ada']))
            ->toBe([200, '{"user":"ada"}'])
            ->and(send($app, 'GET', '/me'))
            ->toBe([200, '{"user":null}']);
    });
});
