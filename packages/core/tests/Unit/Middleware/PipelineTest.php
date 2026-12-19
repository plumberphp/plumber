<?php

declare(strict_types=1);

use Plumber\Http\Factory\HttpFactory;
use Plumber\Middleware\Internal\CallableMiddleware;
use Plumber\Middleware\Internal\LazyMiddleware;
use Plumber\Middleware\Internal\Pipeline;
use Plumber\Tests\Support\ArrayContainer;
use Plumber\Tests\Support\CallbackHandler;
use Plumber\Tests\Support\Fixture\NotAMiddleware;
use Plumber\Tests\Support\Requests;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** A middleware that appends to a shared list before and after the rest of the chain. */
function plumberTracing(array &$events, string $name): MiddlewareInterface
{
    return new CallableMiddleware(
        static function (ServerRequestInterface $request, RequestHandlerInterface $handler) use (&$events, $name): ResponseInterface {
            $events[] = "{$name}:in";
            $response = $handler->handle($request);
            $events[] = "{$name}:out";

            return $response;
        },
    );
}

function plumberOkFinal(): Closure
{
    return static fn(): ResponseInterface => new HttpFactory()->createResponse(200);
}

describe('Pipeline', function (): void {
    it('goes straight to the final handler when there is no middleware', function (): void {
        $response = Pipeline::of(new ArrayContainer(), [], plumberOkFinal())->handle(Requests::make('GET', '/'));

        expect($response->getStatusCode())->toBe(200);
    });

    it('runs middleware in order around the final handler', function (): void {
        $events = [];
        $pipeline = Pipeline::of(
            new ArrayContainer(),
            [plumberTracing($events, 'a'), plumberTracing($events, 'b'), plumberTracing($events, 'c')],
            function () use (&$events): ResponseInterface {
                $events[] = 'final';

                return new HttpFactory()->createResponse(204);
            },
        );

        $response = $pipeline->handle(Requests::make('GET', '/'));

        expect($events)->toBe(['a:in', 'b:in', 'c:in', 'final', 'c:out', 'b:out', 'a:out'])
            ->and($response->getStatusCode())->toBe(204);
    });

    it('lets a middleware short-circuit', function (): void {
        $reached = [];
        $stop = new CallableMiddleware(static fn() => new HttpFactory()->createResponse(401));
        $pipeline = Pipeline::of(new ArrayContainer(), [$stop, plumberTracing($reached, 'never')], plumberOkFinal());

        expect($pipeline->handle(Requests::make('GET', '/'))->getStatusCode())->toBe(401)
            ->and($reached)->toBe([]);
    });

    it('passes request changes down the chain', function (): void {
        $pipeline = Pipeline::of(
            new ArrayContainer(),
            [new CallableMiddleware(static fn($r, $h) => $h->handle($r->withAttribute('seen', 'yes')))],
            static fn(ServerRequestInterface $r): ResponseInterface => new HttpFactory()
                ->createResponse(200)
                ->withHeader('X-Seen', (string) $r->getAttribute('seen')),
        );

        expect($pipeline->handle(Requests::make('GET', '/'))->getHeaderLine('X-Seen'))->toBe('yes');
    });

    it('is immutable: it can be handled repeatedly', function (): void {
        $events = [];
        $pipeline = Pipeline::of(new ArrayContainer(), [plumberTracing($events, 'a')], plumberOkFinal());

        $pipeline->handle(Requests::make('GET', '/'));
        $pipeline->handle(Requests::make('GET', '/'));

        expect($events)->toBe(['a:in', 'a:out', 'a:in', 'a:out']);
    });

    it('is freed with its last reference, without the cycle collector', function (): void {
        gc_disable();

        try {
            $events = [];
            $pipeline = Pipeline::of(
                new ArrayContainer(),
                [plumberTracing($events, 'a'), plumberTracing($events, 'b')],
                plumberOkFinal(),
            );
            $pipeline->handle(Requests::make('GET', '/'));
            $reference = WeakReference::create($pipeline);

            unset($pipeline);

            expect($reference->get())->toBeNull();
        } finally {
            gc_enable();
        }
    });

    it('stays flat across requests: handling builds nothing that outlives it', function (): void {
        $noop = new CallableMiddleware(static fn($r, $h) => $h->handle($r));
        $pipeline = Pipeline::of(new ArrayContainer(), [$noop, $noop, $noop], plumberOkFinal());
        $request = Requests::make('GET', '/');
        for ($i = 0; $i < 10; $i++) {
            $pipeline->handle($request);
        }

        $before = memory_get_usage();
        for ($i = 0; $i < 1_000; $i++) {
            $pipeline->handle($request);
        }

        expect(memory_get_usage() - $before)->toBeLessThan(1_024);
    });

    describe('specs', function (): void {
        it('wraps closures', function (): void {
            $pipeline = Pipeline::of(
                new ArrayContainer(),
                [static fn(ServerRequestInterface $r, RequestHandlerInterface $h) => $h->handle($r)->withHeader('X-Closure', '1')],
                plumberOkFinal(),
            );

            expect($pipeline->handle(Requests::make('GET', '/'))->getHeaderLine('X-Closure'))->toBe('1');
        });

        it('keeps middleware instances as they are', function (): void {
            $middleware = new CallableMiddleware(static fn($r, $h) => $h->handle($r)->withHeader('X-Instance', '1'));

            $response = Pipeline::of(new ArrayContainer(), [$middleware], plumberOkFinal())->handle(Requests::make('GET', '/'));

            expect($response->getHeaderLine('X-Instance'))->toBe('1');
        });

        it('defers class names to the container until a request arrives', function (): void {
            $middleware = new CallableMiddleware(static fn($r, $h) => $h->handle($r)->withHeader('X-Lazy', '1'));
            $container = new ArrayContainer(['lazy.middleware' => $middleware]);

            $pipeline = Pipeline::of($container, ['lazy.middleware'], plumberOkFinal());
            expect($container->gets)->toBe(0);

            $response = $pipeline->handle(Requests::make('GET', '/'));

            expect($container->gets)->toBe(1)
                ->and($response->getHeaderLine('X-Lazy'))->toBe('1');
        });
    });
});

describe('CallableMiddleware', function (): void {
    it('delegates to the closure', function (): void {
        $handler = new CallbackHandler();
        $middleware = new CallableMiddleware(static fn($r, $h) => $h->handle($r)->withStatus(202));

        expect($middleware->process(Requests::make('GET', '/'), $handler)->getStatusCode())->toBe(202)
            ->and($handler->requests)->toHaveCount(1);
    });
});

describe('LazyMiddleware', function (): void {
    it('resolves the middleware on process() and runs it', function (): void {
        $inner = new CallableMiddleware(static fn() => new HttpFactory()->createResponse(418));
        $container = new ArrayContainer(['m' => $inner]);

        $lazy = new LazyMiddleware($container, 'm');
        expect($container->gets)->toBe(0);

        expect($lazy->process(Requests::make('GET', '/'), new CallbackHandler())->getStatusCode())->toBe(418)
            ->and($container->gets)->toBe(1);
    });

    it('rejects an entry that is not a PSR-15 middleware', function (): void {
        $container = new ArrayContainer([NotAMiddleware::class => new NotAMiddleware()]);

        expect(fn() => new LazyMiddleware($container, NotAMiddleware::class)->process(Requests::make('GET', '/'), new CallbackHandler()))
            ->toThrow(LogicException::class, NotAMiddleware::class . ' is not a PSR-15 middleware.');
    });
});
