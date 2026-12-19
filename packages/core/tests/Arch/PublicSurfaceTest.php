<?php

declare(strict_types=1);

namespace Plumber\Tests\Arch;

use ReflectionClass;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;

/**
 * Every class of every package under packages/<name>/src, by the root autoload's PSR-4 map.
 *
 * @return list<class-string>
 */
function corePromisedTypes(): array
{
    $root = dirname(__DIR__, 4);
    /** @var array{autoload: array{psr-4: array<string, string>}} $composer */
    $composer = json_decode((string) file_get_contents("{$root}/composer.json"), true, flags: JSON_THROW_ON_ERROR);
    $types = [];
    foreach ($composer['autoload']['psr-4'] as $prefix => $directory) {
        $base = "{$root}/" . rtrim($directory, '/');
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)) as $file) {
            /** @var \SplFileInfo $file */
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $relative = substr($file->getPathname(), strlen($base) + 1, -4);
            $name = $prefix . str_replace('/', '\\', $relative);
            // The core prefix (Plumber\) also covers the packages' namespaces: each package is listed under its own.
            if ($prefix === 'Plumber\\' && !str_starts_with($file->getPathname(), "{$root}/packages/core/")) {
                continue;
            }

            if (class_exists($name) || interface_exists($name) || enum_exists($name) || trait_exists($name)) {
                $types[] = $name;
            }
        }
    }

    sort($types);

    return array_values(array_unique($types));
}

function coreIsInternalName(string $name): bool
{
    return str_contains($name, '\\Internal\\');
}

function coreTaggedInternal(string|false $docComment): bool
{
    return $docComment !== false && preg_match('/@internal\b/', $docComment) === 1;
}

/** @return list<string> the class names a native type mentions */
function coreTypeNames(?ReflectionType $type): array
{
    return match (true) {
        $type instanceof ReflectionNamedType => $type->isBuiltin() ? [] : [$type->getName()],
        $type instanceof ReflectionUnionType, $type instanceof ReflectionIntersectionType => array_merge(
            ...array_map(coreTypeNames(...), $type->getTypes()),
        ),
        default => [],
    };
}

/** @return list<string> where a promised type names an Internal\ one, as "Type::member names Internal\Type" */
function coreInternalLeaks(string $type): array
{
    $class = new ReflectionClass($type);
    $leaks = [];
    $note = static function (string $where, array $names) use (&$leaks): void {
        foreach ($names as $name) {
            if (coreIsInternalName($name)) {
                $leaks[] = "{$where} names {$name}";
            }
        }
    };

    $parent = $class->getParentClass();
    $note("{$type} extends", $parent === false ? [] : [$parent->getName()]);
    $note("{$type} implements", $class->getInterfaceNames());

    foreach ($class->getMethods() as $method) {
        if ($method->getDeclaringClass()->getName() !== $type || $method->isPrivate()) {
            continue;
        }

        if (coreTaggedInternal($method->getDocComment())) {
            continue;
        }

        $where = "{$type}::{$method->getName()}()";
        $note($where, coreTypeNames($method->getReturnType()));
        foreach ($method->getParameters() as $parameter) {
            $note("{$where} \${$parameter->getName()}", coreTypeNames($parameter->getType()));
        }
    }

    foreach ($class->getProperties() as $property) {
        if (
            $property->getDeclaringClass()->getName() !== $type
            || $property->isPrivate()
            || coreTaggedInternal($property->getDocComment())
        ) {
            continue;
        }

        $note("{$type}::\${$property->getName()}", coreTypeNames($property->getType()));
    }

    foreach ($class->getReflectionConstants() as $constant) {
        if (
            $constant->getDeclaringClass()->getName() !== $type
            || $constant->isPrivate()
            || coreTaggedInternal($constant->getDocComment())
        ) {
            continue;
        }

        $value = $constant->getValue();
        $note("{$type}::{$constant->getName()}", [
            ...coreTypeNames($constant->getType()),
            ...(is_object($value) ? [$value::class] : []),
        ]);
    }

    return $leaks;
}

describe('the public surface', function (): void {
    it('finds the types of every package', function (): void {
        $types = corePromisedTypes();

        expect($types)
            ->toContain(\Plumber\App::class)
            ->toContain(\Plumber\Database\Database::class)
            ->toContain(\Plumber\Redis\Redis::class)
            ->toContain(\Plumber\RabbitMq\RabbitMq::class);
    });

    it('promises only the command line of codegen and mcp: their classes are all Internal', function (): void {
        $promised = array_filter(
            corePromisedTypes(),
            static fn(string $type): bool => (
                (str_starts_with($type, 'Plumber\\Codegen\\') || str_starts_with($type, 'Plumber\\Mcp\\'))
                && !coreIsInternalName($type)
            ),
        );

        expect(array_values($promised))->toBe([]);
    });

    it('never names an Internal type outside Internal and @internal', function (): void {
        $leaks = [];
        foreach (corePromisedTypes() as $type) {
            $class = new ReflectionClass($type);
            if (coreIsInternalName($type) || coreTaggedInternal($class->getDocComment())) {
                continue;
            }

            $leaks = [...$leaks, ...coreInternalLeaks($type)];
        }

        expect($leaks)->toBe([]);
    });
});
