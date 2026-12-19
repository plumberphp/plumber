<?php

declare(strict_types=1);

namespace Plumber\Tests\Unit\Routing;

use Closure;
use DateTimeZone;
use LogicException;
use Plumber\Container\Container;
use Plumber\Container\Exception\NotFoundException;
use Plumber\Http\Exception\HttpException;
use Plumber\Http\Message\ServerRequest;
use Plumber\Http\Responder;
use Plumber\Routing\Internal\HandlerInvoker;
use Plumber\Tests\Support\ArrayContainer;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionProperty;
use WeakReference;

final class Clock
{
    public function now(): string
    {
        return 'noon';
    }
}

final class InvokableHandler
{
    public function __invoke(string $name): string
    {
        return "hello {$name}";
    }
}

final class Counter
{
    public int $calls = 0;
}

final class NewDefaultHandler
{
    public function show(Counter $counter = new Counter()): string
    {
        return (string) ++$counter->calls;
    }
}

final class MethodHandler
{
    public function __construct(public readonly Clock $clock) {}

    public function show(int $id): array
    {
        return ['id' => $id, 'at' => $this->clock->now()];
    }

    public function broken(int $missing): void {}
}

function plumberInvoker(?Container $container = null): HandlerInvoker
{
    return new HandlerInvoker($container ?? new Container(), new Responder());
}

function plumberRequest(): ServerRequest
{
    return new ServerRequest('GET', '/');
}

describe('HandlerInvoker', function (): void {
    it('turns the return value into a response', function (mixed $value, int $status, string $body): void {
        $response = plumberInvoker()->invoke(static fn() => $value, plumberRequest(), []);

        expect($response->getStatusCode())->toBe($status)->and((string) $response->getBody())->toBe($body);
    })->with([
        'string' => ['hi', 200, 'hi'],
        'null' => [null, 204, ''],
        'array' => [['a' => 1], 200, '{"a":1}'],
    ]);

    it('passes a response through', function (): void {
        $response = new Responder()->text('x', 201);

        expect(plumberInvoker()->invoke(static fn() => $response, plumberRequest(), []))->toBe($response);
    });

    it('rejects a value it cannot turn into a response', function (): void {
        expect(static fn() => plumberInvoker()->invoke(static fn() => 42, plumberRequest(), []))
            ->toThrow(LogicException::class, 'Cannot turn a value of type int');
    });

    it('fills a parameter from the route parameter of that name, cast to its type', function (): void {
        $handler = static fn(int $id, string $slug, bool $flag, float $ratio): array => [$id, $slug, $flag, $ratio];

        $response = plumberInvoker()->invoke($handler, plumberRequest(), ['id' => '7', 'slug' => 'x', 'flag' => 'true', 'ratio' => '1.5']);

        expect((string) $response->getBody())->toBe('[7,"x",true,1.5]');
    });

    it('answers 404 when a route parameter does not fit its type', function (): void {
        $caught = null;
        try {
            plumberInvoker()->invoke(static fn(int $id) => 'x', plumberRequest(), ['id' => '042']);
        } catch (HttpException $e) {
            $caught = $e;
        }

        expect($caught?->status)->toBe(404);
    });

    it('injects the request by type, concrete or interface', function (): void {
        $request = plumberRequest();
        $seen = [];
        plumberInvoker()->invoke(static function (ServerRequestInterface $a, ServerRequest $b) use (&$seen, $request): string {
            $seen = [$a === $request, $b === $request];

            return '';
        }, $request, []);

        expect($seen)->toBe([true, true]);
    });

    it('prefers the request over a route parameter of the same name', function (): void {
        $request = plumberRequest();
        $got = null;
        plumberInvoker()->invoke(static function (ServerRequestInterface $request) use (&$got): string {
            $got = $request;

            return '';
        }, $request, ['request' => 'oops']);

        expect($got)->toBe($request);
    });

    it('injects classes from the container', function (): void {
        $container = new Container();
        $clock = new Clock();
        $container->instance(Clock::class, $clock);
        $got = null;

        plumberInvoker($container)->invoke(static function (Clock $clock) use (&$got): string {
            $got = $clock;

            return '';
        }, plumberRequest(), []);

        expect($got)->toBe($clock);
    });

    it('falls back to the default value of a parameter nothing else provides', function (): void {
        $got = [];
        plumberInvoker()->invoke(static function (
            ?\Countable $unbound = null,
            int $withDefault = 5,
            ?string $nullable = 'kept',
            ?int $nothing = null,
        ) use (&$got): string {
            $got = [$unbound, $withDefault, $nullable, $nothing];

            return '';
        }, plumberRequest(), []);

        expect($got)->toBe([null, 5, 'kept', null]);
    });

    it('gives a class-typed parameter its binding, else its default, else an autowired instance', function (): void {
        $container = new Container();
        $handler = static fn(Clock $clock, DateTimeZone $zone = new DateTimeZone('UTC')): array => [
            $clock->now(),
            $zone->getName(),
        ];

        expect((string) plumberInvoker($container)->invoke($handler, plumberRequest(), [])->getBody())->toBe('["noon","UTC"]');

        $container->set(DateTimeZone::class, static fn(): DateTimeZone => new DateTimeZone('Europe/Budapest'));

        expect((string) plumberInvoker($container)->invoke($handler, plumberRequest(), [])->getBody())->toBe(
            '["noon","Europe/Budapest"]',
        );
    });

    it('asks another PSR-11 container through has(), which cannot tell a binding from autowiring', function (): void {
        $zone = new DateTimeZone('Asia/Tokyo');
        $invoker = new HandlerInvoker(new ArrayContainer([DateTimeZone::class => $zone]), new Responder());

        $response = $invoker->invoke(
            static fn(DateTimeZone $zone = new DateTimeZone('UTC')): string => $zone->getName(),
            plumberRequest(),
            [],
        );

        expect((string) $response->getBody())->toBe('Asia/Tokyo');
    });

    it('passes null for a nullable parameter without default or binding', function (): void {
        $got = 'unset';
        plumberInvoker()->invoke(static function (?int $x) use (&$got): string {
            $got = $x;

            return '';
        }, plumberRequest(), []);

        expect($got)->toBeNull();
    });

    it('uses the default value of a parameter nothing provides', function (): void {
        $got = null;
        plumberInvoker()->invoke(static function (int $x = 9) use (&$got): string {
            $got = $x;

            return '';
        }, plumberRequest(), []);

        expect($got)->toBe(9);
    });

    it('leaves an untyped route parameter a string', function (): void {
        $response = plumberInvoker()->invoke(static fn($id) => get_debug_type($id) . ':' . $id, plumberRequest(), ['id' => '5']);

        expect((string) $response->getBody())->toBe('string:5');
    });

    it('casts a union-typed route parameter to its narrowest fit', function (string $value, string $expected): void {
        $response = plumberInvoker()->invoke(static fn(int|string $id) => get_debug_type($id), plumberRequest(), ['id' => $value]);

        expect((string) $response->getBody())->toBe($expected);
    })->with([
        'integer' => ['5', 'int'],
        'text' => ['abc', 'string'],
    ]);

    it('casts a nullable route parameter, and passes null without one', function (): void {
        $handler = static fn(?int $id) => var_export($id, true);

        expect((string) plumberInvoker()->invoke($handler, plumberRequest(), ['id' => '5'])->getBody())->toBe('5')
            ->and((string) plumberInvoker()->invoke($handler, plumberRequest(), [])->getBody())->toBe('NULL');
    });

    it('cannot resolve a variadic parameter', function (): void {
        expect(static fn() => plumberInvoker()->invoke(static fn(string ...$rest) => '', plumberRequest(), []))
            ->toThrow(LogicException::class, 'Parameter $rest of ');
    });

    it('cannot resolve a required parameter nothing provides', function (): void {
        expect(static fn() => plumberInvoker()->invoke(static fn(int $x) => '', plumberRequest(), []))
            ->toThrow(LogicException::class, 'Parameter $x of ');
    });

    it('says how to make a parameter resolvable', function (): void {
        expect(static fn() => plumberInvoker()->invoke(static fn(int $x) => '', plumberRequest(), []))->toThrow(
            LogicException::class,
            'cannot be resolved. Name it after a route parameter ({x} in the path), bind its class in the container, or give it a default value.',
        );
    });

    it('cannot resolve a parameter of a class the container cannot build', function (): void {
        expect(static fn() => plumberInvoker()->invoke(static fn(Closure $x) => '', plumberRequest(), []))
            ->toThrow(LogicException::class, 'cannot be resolved');
    });

    it('calls [class, method] handlers on a container-built instance', function (): void {
        $response = plumberInvoker()->invoke([MethodHandler::class, 'show'], plumberRequest(), ['id' => '3']);

        expect((string) $response->getBody())->toBe('{"id":3,"at":"noon"}');
    });

    it('calls a class-string handler through __invoke', function (): void {
        $response = plumberInvoker()->invoke(InvokableHandler::class, plumberRequest(), ['name' => 'bob']);

        expect((string) $response->getBody())->toBe('hello bob');
    });

    it('names the class and method of a parameter it cannot resolve', function (): void {
        expect(static fn() => plumberInvoker()->invoke([MethodHandler::class, 'broken'], plumberRequest(), []))
            ->toThrow(LogicException::class, 'Parameter $missing of ' . MethodHandler::class . '::broken() cannot be resolved.');
    });

    it('rejects a handler method that does not exist', function (): void {
        expect(static fn() => plumberInvoker()->invoke([Clock::class, 'nope'], plumberRequest(), []))
            ->toThrow(LogicException::class, Clock::class . '::nope() does not exist.');
        expect(static fn() => plumberInvoker()->invoke(Clock::class, plumberRequest(), []))
            ->toThrow(LogicException::class, Clock::class . '::__invoke() does not exist.');
    });

    it('rejects a non-public handler method', function (): void {
        $handler = new class {
            private function secret(): string
            {
                return 'x';
            }
        };
        $container = new Container();
        $container->instance('svc', $handler);

        expect(static fn() => plumberInvoker($container)->invoke(['svc', 'secret'], plumberRequest(), []))
            ->toThrow(LogicException::class, 'svc::secret() does not exist.');
    });

    it('rejects a handler whose service is not an object',function (): void {
        $container = new Container();
        $container->instance('scalar', 'text');

        expect(static fn() => plumberInvoker($container)->invoke(['scalar', 'x'], plumberRequest(), []))
            ->toThrow(LogicException::class, 'scalar::x() does not exist.');
    });

    it('lets the container fail for an unknown handler class', function (): void {
        expect(static fn() => plumberInvoker()->invoke(['Missing\\Handler', 'x'], plumberRequest(), []))
            ->toThrow(NotFoundException::class);
    });

    it('frees the plan of a closure with the closure, without a gc run', function (): void {
        $invoker = plumberInvoker();
        $closure = static fn(int $id): array => [$id];
        $weak = WeakReference::create($closure);

        $invoker->invoke($closure, plumberRequest(), ['id' => '1']);
        unset($closure);

        expect($weak->get())->toBeNull();
    });

    it('keeps one plan per registered controller method, never one per request', function (): void {
        $invoker = plumberInvoker();
        foreach (range(1, 50) as $id) {
            $invoker->invoke([MethodHandler::class, 'show'], plumberRequest(), ['id' => (string) $id]);
        }

        $plans = new ReflectionProperty($invoker, 'methods')->getValue($invoker);

        expect(array_keys($plans))->toBe([MethodHandler::class . '::show']);
    });

    it('does not share plans between invokers', function (): void {
        $first = plumberInvoker();
        $second = plumberInvoker();
        $first->invoke([MethodHandler::class, 'show'], plumberRequest(), ['id' => '1']);

        expect(new ReflectionProperty($second, 'methods')->getValue($second))->toBe([]);
    });

    it('builds a default that is an object per call, not once per plan', function (): void {
        $invoker = plumberInvoker();
        $handler = [NewDefaultHandler::class, 'show'];

        expect((string) $invoker->invoke($handler, plumberRequest(), [])->getBody())->toBe('1')
            ->and((string) $invoker->invoke($handler, plumberRequest(), [])->getBody())->toBe('1')
            ->and(new ReflectionProperty($invoker, 'methods')->getValue($invoker))->toBe([]);
    });

    it('keeps the same answer for a cached plan', function (): void {
        $invoker = plumberInvoker();
        $handler = static fn(ServerRequestInterface $request, int $id, string $q = 'none'): array => [$id, $q];

        foreach ([1, 2] as $_) {
            expect((string) $invoker->invoke($handler, plumberRequest(), ['id' => '7'])->getBody())->toBe('[7,"none"]');
        }
    });

    it('returns a ResponseInterface', function (): void {
        expect(plumberInvoker()->invoke(static fn() => 'x', plumberRequest(), []))->toBeInstanceOf(ResponseInterface::class);
    });
});
