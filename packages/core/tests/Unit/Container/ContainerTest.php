<?php

declare(strict_types=1);

namespace Plumber\Tests\Unit\Container;

use DateTimeZone;
use Plumber\Container\Container;
use Plumber\Container\Exception\ContainerException;
use Plumber\Container\Exception\NotFoundException;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;

interface Contract {}

abstract class AbstractThing {}

enum Suit: string
{
    case Hearts = 'h';
}

final class Plain {}

final class NeedsPlain
{
    public function __construct(
        public readonly Plain $plain,
    ) {}
}

final class NeedsNeedsPlain
{
    public function __construct(
        public readonly NeedsPlain $inner,
        public readonly Plain $plain,
    ) {}
}

final class CycleA
{
    public function __construct(
        public readonly CycleB $b,
    ) {}
}

final class CycleB
{
    public function __construct(
        public readonly CycleC $c,
    ) {}
}

final class CycleC
{
    public function __construct(
        public readonly CycleA $a,
    ) {}
}

final class NullableClassNoDefault
{
    public function __construct(
        public readonly ?Contract $x,
    ) {}
}

final class NullableClassDefaultNull
{
    public function __construct(
        public readonly ?Contract $x = null,
    ) {}
}

final class NullableBuiltinNoDefault
{
    public function __construct(
        public readonly ?string $s,
    ) {}
}

final class NullableUnionNoDefault
{
    public function __construct(
        public readonly int|string|null $s,
    ) {}
}

final class BuiltinDefault
{
    public function __construct(
        public readonly int $n = 5,
    ) {}
}

final class BuiltinNoDefault
{
    public function __construct(
        public readonly string $s,
    ) {}
}

final class UntypedNoDefault
{
    public function __construct(
        public $x,
    ) {}
}

final class UnionNoDefault
{
    public function __construct(
        public readonly int|string $x,
    ) {}
}

final class InterfaceDependency
{
    public function __construct(
        public readonly Contract $dependency,
    ) {}
}

final class Variadic
{
    /** @var list<Plain> */
    public array $plains;

    public function __construct(
        public readonly Plain $first,
        Plain ...$rest,
    ) {
        $this->plains = $rest;
    }
}

final class PrivateConstructor
{
    private function __construct() {}
}

final class ContractImpl implements Contract {}

final class ZoneDefault
{
    public function __construct(
        public readonly Plain $plain,
        public readonly DateTimeZone $zone = new DateTimeZone('UTC'),
    ) {}
}

final class ObjectDefaultThenDependency
{
    public function __construct(
        public readonly Contract $contract = new ContractImpl(),
        public readonly int $n = 7,
        public readonly ?Plain $plain = null,
    ) {}
}

describe('registration', function (): void {
    it('resolves itself and the PSR interface', function (): void {
        $container = new Container();

        expect($container->get(Container::class))
            ->toBe($container)
            ->and($container->get(ContainerInterface::class))
            ->toBe($container)
            ->and($container->has(Container::class))
            ->toBeTrue();
    });

    it('answers for itself without holding itself, so its last reference frees it', function (): void {
        $container = new Container();
        $container->set('svc', static fn(): object => new \stdClass());
        $container->get('svc');
        $weak = \WeakReference::create($container);
        unset($container);

        expect($weak->get())->toBeNull();
    });

    it('lets ContainerInterface be bound to another container', function (): void {
        $container = new Container();
        $other = new Container();
        $container->set(ContainerInterface::class, static fn(): Container => $other);

        expect($container->get(ContainerInterface::class))->toBe($other)
            ->and($container->get(Container::class))->toBe($container)
            ->and($container->has(ContainerInterface::class))->toBeTrue();
    });

    it('shares set() services and runs the factory once', function (): void {
        $container = new Container();
        $calls = 0;
        $container->set('svc', static function () use (&$calls): object {
            $calls++;

            return new Plain();
        });

        expect($container->get('svc'))->toBe($container->get('svc'))->and($calls)->toBe(1);
    });

    it('passes the container to factories', function (): void {
        $container = new Container();
        $container->set('a', static fn(Container $c): Container => $c);

        expect($container->get('a'))->toBe($container);
    });

    it('builds factory() services anew on every get', function (): void {
        $container = new Container();
        $container->factory('svc', static fn(): Plain => new Plain());

        expect($container->get('svc'))->not->toBe($container->get('svc'));
    });

    it('bind() answers an id with its target, keeping the target\'s lifetime', function (): void {
        $container = new Container();
        $container->set('shared', static fn(): Plain => new Plain());
        $container->bind(Contract::class, 'shared');
        $container->bind('fresh', Plain::class);

        expect($container->get(Contract::class))
            ->toBe($container->get('shared'))
            ->and($container->get('fresh'))
            ->not->toBe($container->get('fresh'));
    });

    it('share() builds an autowired class once', function (): void {
        $container = new Container();
        $container->share(NeedsPlain::class);

        expect($container->get(NeedsPlain::class))->toBe($container->get(NeedsPlain::class));
    });

    it('answers has() for interfaces and abstract classes repeatedly', function (): void {
        $container = new Container();

        expect($container->has(Contract::class))
            ->toBeFalse()
            ->and($container->has(Contract::class))
            ->toBeFalse()
            ->and($container->has(AbstractThing::class))
            ->toBeFalse()
            ->and($container->has('No\\Such\\Class'))
            ->toBeFalse()
            ->and($container->has(Plain::class))
            ->toBeTrue();
    });

    it('returns a registered instance as is', function (): void {
        $container = new Container();
        $plain = new Plain();
        $container->instance('x', $plain);
        $container->instance('null', null);

        expect($container->get('x'))
            ->toBe($plain)
            ->and($container->has('null'))
            ->toBeTrue()
            ->and($container->get('null'))
            ->toBeNull();
    });

    it('lets the latest registration win, whatever its kind', function (): void {
        $container = new Container();

        $container->set('id', static fn(): string => 'set');
        expect($container->get('id'))->toBe('set');

        $container->instance('id', 'instance');
        expect($container->get('id'))->toBe('instance');

        $container->factory('id', static fn(): string => 'factory');
        expect($container->get('id'))->toBe('factory');

        $container->set('id', static fn(): string => 'set again');
        expect($container->get('id'))->toBe('set again');
    });

    it('replaces an instance and a resolved service with set()', function (): void {
        $container = new Container();

        $container->instance('instance', 'A');
        $container->set('instance', static fn(): string => 'B');

        $container->set('resolved', static fn(): string => 'first');
        expect($container->get('resolved'))->toBe('first');
        $container->set('resolved', static fn(): string => 'second');

        expect($container->get('instance'))->toBe('B')->and($container->get('resolved'))->toBe('second');
    });

    it('binds an interface to an implementation', function (): void {
        $container = new Container();
        $container->set(Contract::class, static fn(): Contract => new ContractImpl());

        expect($container->get(InterfaceDependency::class)->dependency)->toBeInstanceOf(ContractImpl::class);
    });
});

describe('has()', function (): void {
    it('is true for registered ids and autowirable classes', function (): void {
        $container = new Container();
        $container->set('a', static fn(): int => 1);
        $container->factory('b', static fn(): int => 2);
        $container->instance('c', 3);

        expect($container->has('a'))
            ->toBeTrue()
            ->and($container->has('b'))
            ->toBeTrue()
            ->and($container->has('c'))
            ->toBeTrue()
            ->and($container->has(Plain::class))
            ->toBeTrue();
    });

    it('is false for unknown ids and non-instantiable classes', function (string $id): void {
        expect(new Container()->has($id))->toBeFalse();
    })->with([
        'unknown id' => ['nope'],
        'interface' => [Contract::class],
        'abstract class' => [AbstractThing::class],
        'enum' => [Suit::class],
        'private constructor' => [PrivateConstructor::class],
    ]);

    it('is true for an interface once bound', function (): void {
        $container = new Container();
        $container->instance(Contract::class, new ContractImpl());

        expect($container->has(Contract::class))->toBeTrue();
    });
});

describe('get()', function (): void {
    it('throws NotFoundException for an unknown id', function (): void {
        $container = new Container();

        expect(static fn() => $container->get('does.not.exist'))
            ->toThrow(NotFoundException::class, 'No service registered for "does.not.exist"');
        expect(new NotFoundException())->toBeInstanceOf(NotFoundExceptionInterface::class);
    });

    it('says how to fix an unbound interface or a mistyped class', function (): void {
        expect(static fn() => new Container()->get(Contract::class))->toThrow(
            NotFoundException::class,
            'If it is an interface, bind it with $container->set(Foo::class, fn() => …); if it is a class, check its'
            . ' spelling and the autoloader.',
        );
    });

    it('autowires nested dependencies', function (): void {
        $object = new Container()->get(NeedsNeedsPlain::class);

        expect($object)
            ->toBeInstanceOf(NeedsNeedsPlain::class)
            ->and($object->inner->plain)
            ->toBeInstanceOf(Plain::class);
    });

    it('builds a fresh instance of an autowired class on every get', function (): void {
        $container = new Container();

        expect($container->get(Plain::class))->not->toBe($container->get(Plain::class));
    });

    it('autowires from registered services', function (): void {
        $container = new Container();
        $plain = new Plain();
        $container->instance(Plain::class, $plain);

        expect($container->get(NeedsPlain::class)->plain)->toBe($plain);
    });

    it('skips variadic parameters', function (): void {
        $object = new Container()->get(Variadic::class);

        expect($object->plains)->toBe([]);
    });

    it('is a ContainerException for a non-instantiable class', function (string $class, string $message): void {
        $container = new Container();

        expect(static fn() => $container->get($class))->toThrow(ContainerException::class, $message);
        expect(new ContainerException())->toBeInstanceOf(ContainerExceptionInterface::class);
    })->with([
        'abstract' => [AbstractThing::class, 'is not instantiable'],
        'enum' => [Suit::class, 'is not instantiable'],
        'private constructor' => [PrivateConstructor::class, 'is not instantiable'],
    ]);

    it('throws NotFoundException for an unbound interface (class_exists() is false for it)', function (): void {
        $container = new Container();

        expect(static fn() => $container->get(Contract::class))->toThrow(NotFoundException::class);
    });

    it('names the chain of a circular dependency', function (): void {
        $container = new Container();

        expect(static fn() => $container->get(CycleA::class))
            ->toThrow(ContainerException::class, sprintf(
                'Circular dependency: %s -> %s -> %s -> %s.',
                CycleA::class,
                CycleB::class,
                CycleC::class,
                CycleA::class,
            ));
    });

    it('detects a cycle between factories and forgets the chain afterwards', function (): void {
        $container = new Container();
        $container->set('x', static fn(Container $c): mixed => $c->get('y'));
        $container->set('y', static fn(Container $c): mixed => $c->get('x'));

        expect(static fn() => $container->get('x'))
            ->toThrow(ContainerException::class, 'Circular dependency: x -> y -> x.');
        // The chain is cleared, so the same error (not a stale one) comes again.
        expect(static fn() => $container->get('x'))
            ->toThrow(ContainerException::class, 'Circular dependency: x -> y -> x.');
    });

    it('forgets an id after its factory threw', function (): void {
        $container = new Container();
        $fail = true;
        $container->set('flaky', static function () use (&$fail): string {
            if ($fail) {
                throw new \RuntimeException('boom');
            }

            return 'ok';
        });

        expect(static fn() => $container->get('flaky'))->toThrow(\RuntimeException::class, 'boom');
        $fail = false;
        expect($container->get('flaky'))->toBe('ok');
    });
});

describe('parameter resolution', function (): void {
    it('throws for a nullable class type without default and without binding', function (): void {
        $container = new Container();

        expect(static fn() => $container->get(NullableClassNoDefault::class))
            ->toThrow(
                ContainerException::class,
                'Cannot autowire '
                . NullableClassNoDefault::class
                . '::__construct(): parameter $x (?'
                . Contract::class
                . ') has no binding and is not instantiable.',
            );
    });

    it('injects the binding of a nullable class type', function (): void {
        $container = new Container();
        $container->instance(Contract::class, $impl = new ContractImpl());

        expect($container->get(NullableClassNoDefault::class)->x)->toBe($impl);
    });

    it('gives null to a nullable class type with = null and no binding', function (): void {
        expect(new Container()->get(NullableClassDefaultNull::class)->x)->toBeNull();
    });

    it('injects an instance bound to null as null, not the default', function (): void {
        $container = new Container();
        $container->instance(Contract::class, null);

        expect($container->get(NullableClassNoDefault::class)->x)->toBeNull();
    });

    it('injects the very object a shared service resolved to, on every build', function (): void {
        $container = new Container();
        $container->share(Plain::class);
        $first = $container->get(NeedsPlain::class);

        expect($container->get(NeedsPlain::class)->plain)->toBe($first->plain)
            ->and($first->plain)->toBe($container->get(Plain::class));
    });

    it('prefers the binding over the default', function (): void {
        $container = new Container();
        $container->instance(Contract::class, $impl = new ContractImpl());

        expect($container->get(NullableClassDefaultNull::class)->x)->toBe($impl);
    });

    it('gives null to a nullable builtin without default', function (): void {
        expect(new Container()->get(NullableBuiltinNoDefault::class)->s)->toBeNull();
    });

    it('gives null to a nullable union without default', function (): void {
        expect(new Container()->get(NullableUnionNoDefault::class)->s)->toBeNull();
    });

    it('uses a builtin default value', function (): void {
        expect(new Container()->get(BuiltinDefault::class)->n)->toBe(5);
    });

    it('throws for a builtin without default', function (): void {
        $container = new Container();

        expect(static fn() => $container->get(BuiltinNoDefault::class))
            ->toThrow(ContainerException::class, 'parameter $s (string) is not a class and has no default value');
    });

    it('throws for an untyped or union-typed parameter without default', function (string $class, string $type): void {
        $container = new Container();

        expect(static fn() => $container->get($class))->toThrow(ContainerException::class, "({$type}) is not a class");
    })->with([
        'untyped' => [UntypedNoDefault::class, 'no type'],
        'union' => [UnionNoDefault::class, 'string|int'],
    ]);

    it('throws for an unbound interface dependency', function (): void {
        $container = new Container();

        expect(static fn() => $container->get(InterfaceDependency::class))
            ->toThrow(ContainerException::class, 'has no binding and is not instantiable');
    });
});

describe('make()', function (): void {
    it('returns a typed instance', function (): void {
        expect(new Container()->make(Plain::class))->toBeInstanceOf(Plain::class);
    });

    it('returns a registered service of the right type', function (): void {
        $container = new Container();
        $container->set(Contract::class, static fn(): Contract => new ContractImpl());

        expect($container->make(Contract::class))->toBeInstanceOf(ContractImpl::class);
    });

    it('throws when the service is not of the requested type', function (): void {
        $container = new Container();
        $container->set(Plain::class, static fn(): string => 'oops');

        expect(static fn() => $container->make(Plain::class))
            ->toThrow(ContainerException::class, 'Service "' . Plain::class . '" resolved to string.');
    });

    it('propagates NotFoundException', function (): void {
        $container = new Container();

        expect(static fn() => $container->make('Nope\\Missing'))->toThrow(NotFoundException::class);
    });
});

describe('constructor plans', function (): void {
    it('reads bindings on every build, not when the plan was made', function (): void {
        $container = new Container();

        expect($container->get(NullableClassDefaultNull::class)->x)->toBeNull();

        $container->instance(Contract::class, $impl = new ContractImpl());

        expect($container->get(NullableClassDefaultNull::class)->x)->toBe($impl);
    });

    it('builds a class whose dependency was missing at first once it is bound', function (): void {
        $container = new Container();

        expect(static fn() => $container->get(InterfaceDependency::class))->toThrow(ContainerException::class);

        $container->set(Contract::class, static fn(): Contract => new ContractImpl());

        expect($container->get(InterfaceDependency::class)->dependency)->toBeInstanceOf(ContractImpl::class);
    });

    it('evaluates an object default afresh for every build, around resolved parameters', function (): void {
        $container = new Container();
        $first = $container->get(ObjectDefaultThenDependency::class);
        $second = $container->get(ObjectDefaultThenDependency::class);

        expect($first->contract)
            ->toBeInstanceOf(ContractImpl::class)
            ->and($first->contract)
            ->not
            ->toBe($second->contract)
            ->and($first->n)
            ->toBe(7)
            ->and($first->plain)
            ->toBeNull();

        $plain = new Plain();
        $container->instance(Plain::class, $plain);

        expect($container->get(ObjectDefaultThenDependency::class)->plain)->toBe($plain);
    });

    it('gives a class-typed parameter its binding, else its default, else an autowired instance', function (): void {
        $container = new Container();
        $zone = $container->get(ZoneDefault::class);

        expect($zone->zone->getName())
            ->toBe('UTC')
            ->and($zone->plain)
            ->toBeInstanceOf(Plain::class);

        $container->set(DateTimeZone::class, static fn(): DateTimeZone => new DateTimeZone('Europe/Budapest'));

        expect($container->get(ZoneDefault::class)->zone->getName())->toBe('Europe/Budapest');
    });

    it('tells a binding from an autowirable class', function (): void {
        $container = new Container();
        $container->set('id', static fn(): Plain => new Plain());

        expect($container->bound('id'))
            ->toBeTrue()
            ->and($container->bound(Container::class))
            ->toBeTrue()
            ->and($container->bound(Plain::class))
            ->toBeFalse()
            ->and($container->has(Plain::class))
            ->toBeTrue();
    });

    it('keeps failing for a class that cannot be autowired', function (): void {
        $container = new Container();

        expect(static fn() => $container->get(PrivateConstructor::class))
            ->toThrow(ContainerException::class)
            ->and(static fn() => $container->get(PrivateConstructor::class))
            ->toThrow(ContainerException::class)
            ->and($container->has(PrivateConstructor::class))
            ->toBeFalse()
            ->and($container->has(PrivateConstructor::class))
            ->toBeFalse();
    });

    it('registers fallbacks only for ids without a binding', function (): void {
        $container = new Container();
        $kept = new Plain();
        $instance = new Plain();
        $other = static fn(): Plain => new Plain();
        $container->instance('kept', $kept);
        $container->set('defined', static fn(): Plain => $instance);
        $container->factory('fresh', static fn(): Plain => new Plain());

        $container->fallback(['kept' => $other, 'defined' => $other, 'fresh' => $other, 'new' => $other]);

        expect($container->get('kept'))->toBe($kept)
            ->and($container->get('defined'))->toBe($instance)
            ->and($container->get('fresh'))->not->toBe($container->get('fresh'))
            ->and($container->get('new'))->toBeInstanceOf(Plain::class)
            ->and($container->has('new'))->toBeTrue();
    });

    it('registers fallback instances only for ids without a binding, and lets a later binding replace them', function (): void {
        $container = new Container();
        $kept = new Plain();
        $defined = new Plain();
        $default = new Plain();
        $container->instance('kept', $kept);
        $container->set('defined', static fn(): Plain => $defined);

        $container->fallbackInstances([
            'kept' => $default,
            'defined' => $default,
            'new' => $default,
            Container::class => $default,
        ]);

        expect($container->get('kept'))->toBe($kept)
            ->and($container->get('defined'))->toBe($defined)
            ->and($container->get('new'))->toBe($default)
            ->and($container->get(Container::class))->toBe($container);

        $replacement = new Plain();
        $container->set('new', static fn(): Plain => $replacement);

        expect($container->get('new'))->toBe($replacement);
    });

    it('builds a fallback lazily, once, with the container', function (): void {
        $container = new Container();
        $container->instance('name', 'logger');
        $built = 0;
        $container->fallback([
            'service' => static function (Container $c) use (&$built): string {
                ++$built;

                return 'built for ' . $c->get('name');
            },
        ]);

        expect($built)->toBe(0);

        expect($container->get('service'))
            ->toBe('built for logger')
            ->and($container->get('service'))
            ->toBe('built for logger')
            ->and($built)
            ->toBe(1);
    });

    it('lets a binding made after a fallback replace it', function (): void {
        $container = new Container();
        $container->fallback([Contract::class => static fn(): Contract => new class implements Contract {}]);
        $replacement = new class implements Contract {};
        $container->instance(Contract::class, $replacement);

        expect($container->get(Contract::class))->toBe($replacement);

        $container->fallback([Contract::class => static fn(): Contract => new class implements Contract {}]);
        $container->set(Contract::class, static fn(): Contract => new class implements Contract {});

        expect($container->get(Contract::class))->not->toBe($replacement);
    });
});
