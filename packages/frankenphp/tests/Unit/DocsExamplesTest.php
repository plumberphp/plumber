<?php

declare(strict_types=1);

namespace Plumber\FrankenPhp\Tests\Unit\DocsExamples;

use LogicException;
use Plumber\App;
use Plumber\Container\Container;
use Plumber\FrankenPhp\Tests\Support\ErrorLog;
use Plumber\Http\Factory\HttpFactory;
use Plumber\Runtime\LastResort;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

// The samples of docs/index.md ("When a request fails", "State on a shared object", "Test for leaks without
// FrankenPHP"), with the output the page prints. Change a sample there and change it here.

final class CurrentUser
{
    public ?string $name = null;
}

/** "bootstrap.php: wrong": writes the user into a service that lives as long as the worker. */
final class Identify implements MiddlewareInterface
{
    public function __construct(
        private CurrentUser $user,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface
    {
        if ($request->hasHeader('x-user')) {
            $this->user->name = $request->getHeaderLine('x-user');
        }

        return $next->handle($request);
    }
}

/** "bootstrap.php: right": the user travels on the request. */
final readonly class ReadUser implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface
    {
        $name = $request->getHeaderLine('x-user');

        return $next->handle($request->withAttribute('user', $name === '' ? null : $name));
    }
}

/** What each page sample's `return $app;` hands to a worker script. */
function wrongBootstrap(): App
{
    $container = new Container();
    $container->set(CurrentUser::class, static fn(): CurrentUser => new CurrentUser());

    $app = new App($container);
    $app->middleware(Identify::class);
    $app->get('/me', static fn(CurrentUser $user): array => ['user' => $user->name]);

    return $app;
}

function rightBootstrap(): App
{
    $app = new App();
    $app->middleware(ReadUser::class);
    $app->get('/me', static fn(ServerRequestInterface $request): array => ['user' => $request->getAttribute('user')]);

    return $app;
}

/** @return list<string> the body of each GET /me, the first with an x-user header, the rest without */
function meTwice(App $app): array
{
    $factory = new HttpFactory();
    $first = $app->handle($factory->createServerRequest('GET', '/me')->withHeader('x-user', 'alice'));
    $second = $app->handle($factory->createServerRequest('GET', '/me'));

    return [(string) $first->getBody(), (string) $second->getBody()];
}

describe('the documented worker-mode pitfall', function (): void {
    it('answers the anonymous request as alice when the user lives in a shared service', function (): void {
        expect(meTwice(wrongBootstrap()))->toBe(['{"user":"alice"}', '{"user":"alice"}']);
    });

    it('keeps the user on the request, so the anonymous request stays anonymous', function (): void {
        expect(meTwice(rightBootstrap()))->toBe(['{"user":"alice"}', '{"user":null}']);
    });
});

describe('the documented request failures', function (): void {
    it('answers a throwing handler with the app\'s JSON 500', function (): void {
        $app = new App();
        $app->get('/boom', static fn(): never => throw new RuntimeException('boom'));
        $response = null;

        ErrorLog::capture(static function () use ($app, &$response): void {
            $response = $app->handle(new HttpFactory()->createServerRequest('GET', '/boom'));
        });

        expect($response->getStatusCode())->toBe(500)
            ->and((string) $response->getBody())->toBe('{"error":"Internal Server Error"}');
    });

    it('leaves a broken binding to LastResort, which logs one line and fails every request the same way', function (): void {
        $container = new Container();
        $container->set(LoggerInterface::class, static fn() => throw new LogicException('LOG_FILE is not set'));
        $app = new App($container);
        $app->get('/', static fn(): array => []);
        $serve = static fn() => LastResort::serve(static function () use ($app): void {
            $app->handle(new HttpFactory()->createServerRequest('GET', '/'));
        });

        // A CLI test run may already have sent headers: http_response_code() then only warns.
        set_error_handler(static fn(int $no, string $message): bool => str_contains($message, 'http_response_code()'));

        try {
            $logs = [ErrorLog::capture($serve), ErrorLog::capture($serve)];
        } finally {
            restore_error_handler();
        }

        $line = '[plumber] LogicException: LOG_FILE is not set in ' . __FILE__ . ':'; // where the factory throws

        expect($logs[0])->toContain($line)
            ->and($logs[1])->toContain($line);
    });
});
