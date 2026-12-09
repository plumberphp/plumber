<?php

declare(strict_types=1);

namespace Plumber\FrankenPhp\Tests\Unit\SkillExamples;

use Plumber\App;
use Plumber\Container\Container;
use Plumber\Http\Factory\HttpFactory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

// The samples of packages/frankenphp/skills/plumber-frankenphp/SKILL.md, with the answers it prints.
// Change a sample there and change it here.

final class CurrentUser
{
    public ?string $name = null;
}

// Pitfall 1, "Wrong".
final readonly class Authenticate implements MiddlewareInterface
{
    public function __construct(
        private CurrentUser $current,
    ) {}

    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if ($request->hasHeader('x-user')) {
            $this->current->name = $request->getHeaderLine('x-user');
        }

        return $handler->handle($request);
    }
}

// Pitfall 1, "Right".
final readonly class AuthenticateRight implements MiddlewareInterface
{
    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $name = $request->getHeaderLine('x-user') ?: null;

        return $handler->handle($request->withAttribute('user', $name));
    }
}

// Pitfall 2.
final class Tally implements MiddlewareInterface
{
    private int $seen = 0; // survives requests only if this object does

    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        return $handler->handle($request->withAttribute('seen', ++$this->seen));
    }
}

/** @return array{string, string} the bodies of a request with x-user: ada, then one without */
function adaThenAnonymous(App $app): array
{
    $factory = new HttpFactory();
    $first = $app->handle($factory->createServerRequest('GET', '/me')->withHeader('x-user', 'ada'));
    $second = $app->handle($factory->createServerRequest('GET', '/me'));

    return [(string) $first->getBody(), (string) $second->getBody()];
}

/** @return array{string, string} the `seen` attribute of two requests */
function seenTwice(App $app): array
{
    $factory = new HttpFactory();
    $seen = static fn(): string => (string) $app->handle($factory->createServerRequest('GET', '/seen'))->getBody();

    return [$seen(), $seen()];
}

function appWithContainer(): App
{
    $container = new Container();
    $container->instance(LoggerInterface::class, new NullLogger());

    return new App($container);
}

describe('plumber-frankenphp skill: Pitfall 1, request state in a shared service', function (): void {
    it('lets an anonymous request inherit the previous user when the user lives in a shared service', function (): void {
        $app = appWithContainer();
        $app->container->set(CurrentUser::class, static fn(): CurrentUser => new CurrentUser());
        $app->middleware(Authenticate::class);
        $app->get('/me', static fn(CurrentUser $current): array => ['user' => $current->name]);

        expect(adaThenAnonymous($app))->toBe(['{"user":"ada"}', '{"user":"ada"}']);
    });

    it('keeps an anonymous request anonymous when the request carries the user', function (): void {
        $app = appWithContainer();
        $app->middleware(AuthenticateRight::class);
        $app->get('/me', static fn(ServerRequestInterface $request): array => [
            'user' => $request->getAttribute('user'),
        ]);

        expect(adaThenAnonymous($app))->toBe(['{"user":"ada"}', '{"user":null}']);
    });
});

describe('plumber-frankenphp skill: Pitfall 2, a middleware that counts', function (): void {
    $seen = static fn(ServerRequestInterface $request): array => ['seen' => $request->getAttribute('seen')];

    it('builds a middleware registered by class name for every request: 1 and 1', function () use ($seen): void {
        $app = appWithContainer();
        $app->middleware(Tally::class);
        $app->get('/seen', $seen);

        expect(seenTwice($app))->toBe(['{"seen":1}', '{"seen":1}']);
    });

    it('serves every request with one instance: 1 and 2', function () use ($seen): void {
        $app = appWithContainer();
        $app->middleware(new Tally());
        $app->get('/seen', $seen);

        expect(seenTwice($app))->toBe(['{"seen":1}', '{"seen":2}']);
    });

    it('serves every request with one object when the class name is bound with set(): 1 and 2', function () use (
        $seen,
    ): void {
        $app = appWithContainer();
        $app->container->set(Tally::class, static fn(): Tally => new Tally());
        $app->middleware(Tally::class);
        $app->get('/seen', $seen);

        expect(seenTwice($app))->toBe(['{"seen":1}', '{"seen":2}']);
    });
});
