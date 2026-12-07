<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Tests\Unit\Routing;

use Closure;
use LogicException;
use NandorDudas\Plumber\Container\Container;
use NandorDudas\Plumber\Container\Exception\NotFoundException;
use NandorDudas\Plumber\Http\Exception\HttpException;
use NandorDudas\Plumber\Http\Message\ServerRequest;
use NandorDudas\Plumber\Http\Responder;
use NandorDudas\Plumber\Routing\HandlerInvoker;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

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

final class MethodHandler
{
    public function __construct(public readonly Clock $clock) {}

    public function show(int $id): array
    {
        return ['id' => $id, 'at' => $this->clock->now()];
    }

    public function broken(int $missing): void {}
}

function invoker(?Container $container = null): HandlerInvoker
{
    return new HandlerInvoker($container ?? new Container(), new Responder());
}

function request(): ServerRequest
{
    return new ServerRequest('GET', '/');
}

describe('HandlerInvoker', function (): void {
    it('turns the return value into a response', function (mixed $value, int $status, string $body): void {
        $response = invoker()->invoke(static fn() => $value, request(), []);

        expect($response->getStatusCode())->toBe($status)->and((string) $response->getBody())->toBe($body);
    })->with([
        'string' => ['hi', 200, 'hi'],
        'null' => [null, 204, ''],
        'array' => [['a' => 1], 200, '{"a":1}'],
    ]);

    it('passes a response through', function (): void {
        $response = new Responder()->text('x', 201);

        expect(invoker()->invoke(static fn() => $response, request(), []))->toBe($response);
    });

    it('rejects a value it cannot turn into a response', function (): void {
        expect(static fn() => invoker()->invoke(static fn() => 42, request(), []))
            ->toThrow(LogicException::class, 'Cannot turn a value of type int');
    });

    it('fills a parameter from the route parameter of that name, cast to its type', function (): void {
        $handler = static fn(int $id, string $slug, bool $flag, float $ratio): array => [$id, $slug, $flag, $ratio];

        $response = invoker()->invoke($handler, request(), ['id' => '7', 'slug' => 'x', 'flag' => 'true', 'ratio' => '1.5']);

        expect((string) $response->getBody())->toBe('[7,"x",true,1.5]');
    });

    it('answers 404 when a route parameter does not fit its type', function (): void {
        $caught = null;
        try {
            invoker()->invoke(static fn(int $id) => 'x', request(), ['id' => '042']);
        } catch (HttpException $e) {
            $caught = $e;
        }

        expect($caught?->status)->toBe(404);
    });

    it('injects the request by type, concrete or interface', function (): void {
        $request = request();
        $seen = [];
        invoker()->invoke(static function (ServerRequestInterface $a, ServerRequest $b) use (&$seen, $request): string {
            $seen = [$a === $request, $b === $request];

            return '';
        }, $request, []);

        expect($seen)->toBe([true, true]);
    });

    it('prefers the request over a route parameter of the same name', function (): void {
        $request = request();
        $got = null;
        invoker()->invoke(static function (ServerRequestInterface $request) use (&$got): string {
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

        invoker($container)->invoke(static function (Clock $clock) use (&$got): string {
            $got = $clock;

            return '';
        }, request(), []);

        expect($got)->toBe($clock);
    });

    it('falls back to the default value of a parameter nothing else provides', function (): void {
        $got = [];
        invoker()->invoke(static function (
            ?\Countable $unbound = null,
            int $withDefault = 5,
            ?string $nullable = 'kept',
            ?int $nothing = null,
        ) use (&$got): string {
            $got = [$unbound, $withDefault, $nullable, $nothing];

            return '';
        }, request(), []);

        expect($got)->toBe([null, 5, 'kept', null]);
    });

    it('passes null for a nullable parameter without default or binding', function (): void {
        $got = 'unset';
        invoker()->invoke(static function (?int $x) use (&$got): string {
            $got = $x;

            return '';
        }, request(), []);

        expect($got)->toBeNull();
    });

    it('uses the default value of a parameter nothing provides', function (): void {
        $got = null;
        invoker()->invoke(static function (int $x = 9) use (&$got): string {
            $got = $x;

            return '';
        }, request(), []);

        expect($got)->toBe(9);
    });

    it('cannot resolve a required parameter nothing provides', function (): void {
        expect(static fn() => invoker()->invoke(static fn(int $x) => '', request(), []))
            ->toThrow(LogicException::class, 'Parameter $x of ');
    });

    it('cannot resolve a parameter of a class the container cannot build', function (): void {
        expect(static fn() => invoker()->invoke(static fn(Closure $x) => '', request(), []))
            ->toThrow(LogicException::class, 'cannot be resolved');
    });

    it('calls [class, method] handlers on a container-built instance', function (): void {
        $response = invoker()->invoke([MethodHandler::class, 'show'], request(), ['id' => '3']);

        expect((string) $response->getBody())->toBe('{"id":3,"at":"noon"}');
    });

    it('calls a class-string handler through __invoke', function (): void {
        $response = invoker()->invoke(InvokableHandler::class, request(), ['name' => 'bob']);

        expect((string) $response->getBody())->toBe('hello bob');
    });

    it('names the class and method of a parameter it cannot resolve', function (): void {
        expect(static fn() => invoker()->invoke([MethodHandler::class, 'broken'], request(), []))
            ->toThrow(LogicException::class, 'Parameter $missing of ' . MethodHandler::class . '::broken() cannot be resolved.');
    });

    it('rejects a handler method that does not exist', function (): void {
        expect(static fn() => invoker()->invoke([Clock::class, 'nope'], request(), []))
            ->toThrow(LogicException::class, Clock::class . '::nope() does not exist.');
        expect(static fn() => invoker()->invoke(Clock::class, request(), []))
            ->toThrow(LogicException::class, Clock::class . '::__invoke() does not exist.');
    });

    it('rejects a handler whose service is not an object', function (): void {
        $container = new Container();
        $container->instance('scalar', 'text');

        expect(static fn() => invoker($container)->invoke(['scalar', 'x'], request(), []))
            ->toThrow(LogicException::class, 'scalar::x() does not exist.');
    });

    it('lets the container fail for an unknown handler class', function (): void {
        expect(static fn() => invoker()->invoke(['Missing\\Handler', 'x'], request(), []))
            ->toThrow(NotFoundException::class);
    });

    it('returns a ResponseInterface', function (): void {
        expect(invoker()->invoke(static fn() => 'x', request(), []))->toBeInstanceOf(ResponseInterface::class);
    });
});
