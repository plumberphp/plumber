<?php

declare(strict_types=1);

// The API reference, generated from the code: every promised type of each package, with its public signatures and the
// first paragraph of its docblock, in docs/reference/api/<package>.md (served at /reference/api/<package>).
//
//   php bin/api-surface.php           writes the pages
//   php bin/api-surface.php --check   fails if a page doesn't match the code (docs.yml)
//
// Promised means public API (docs/reference/versioning.md): not in an `Internal` namespace, not marked @internal.
// Only what a type declares itself is listed; what it inherits is on the page of the type it inherits from. The diff
// of these pages shows every API change in review.

$root = dirname(__DIR__);
require "{$root}/vendor/autoload.php";

/**
 * The first paragraph of a docblock, on one line; '' when there is none.
 */
function apiSummary(string|false $doc): string
{
    if ($doc === false) {
        return '';
    }

    $lines = [];

    foreach (preg_split('/\R/', $doc) ?: [] as $line) {
        $line = trim((string) preg_replace('~^\s*(?:/\*\*|\*/|\*)\s?~', '', rtrim($line, " */\t")));

        if ($line === '' && $lines !== []) {
            break;
        }

        if (str_starts_with($line, '@')) {
            break;
        }

        if ($line !== '') {
            $lines[] = $line;
        }
    }

    // Outside `code`, a page is a Vue template: escape what it would read as a tag or an interpolation.
    $parts = preg_split('/(`[^`]*`)/', implode(' ', $lines), flags: PREG_SPLIT_DELIM_CAPTURE) ?: [];

    return implode('', array_map(static fn(string $part): string => (
        str_starts_with($part, '`')
            ? $part
            : strtr($part, [
                '<' => '&lt;',
                '>' => '&gt;',
                '{' => '&#123;',
                '}' => '&#125;',
            ])
    ), $parts));
}

function apiIsInternal(ReflectionClass $class): bool
{
    return str_contains($class->getName() . '\\', '\\Internal\\') || apiTaggedInternal($class->getDocComment());
}

/**
 * Tagged `@internal`, in a docblock of several lines or of one: a type, or a member of a public type, that the promise
 * leaves out.
 */
function apiTaggedInternal(string|false $docComment): bool
{
    return preg_match('#^\s*(?:/\*\*|\*)\s*@internal\b#m', (string) $docComment) === 1;
}

/**
 * A parameter as declared, its default value written as in the source (PHP prints the expression).
 */
function apiParameter(ReflectionParameter $parameter): string
{
    $type = $parameter->getType();
    $text =
        ($type === null ? '' : "{$type} ")
        . ($parameter->isPassedByReference() ? '&' : '')
        . ($parameter->isVariadic() ? '...' : '')
        . '$'
        . $parameter->getName();

    $default = [];
    if ($parameter->isDefaultValueAvailable() && preg_match('/ = (.*) \]$/', (string) $parameter, $default) === 1) {
        $value = $default[1];
        // An unqualified global constant in a namespace (SEEK_SET) prints as the namespaced name PHP tries first.
        $constant = $parameter->isDefaultValueConstant() ? (string) $parameter->getDefaultValueConstantName() : '';
        $short = substr((string) strrchr('\\' . $constant, '\\'), offset: 1);
        if ($constant !== '' && !str_contains($constant, '::') && !defined($constant) && defined($short)) {
            $value = '\\' . $short;
        }

        $text .= ' = ' . match ($value) {
            'NULL' => 'null',
            'TRUE' => 'true',
            'FALSE' => 'false',
            default => $value,
        };
    }

    return $text;
}

function apiMethod(ReflectionMethod $method): string
{
    $modifiers = implode(' ', Reflection::getModifierNames($method->getModifiers()));
    $parameters = array_map(apiParameter(...), $method->getParameters());
    $signature = "{$modifiers} function {$method->getName()}(" . implode(', ', $parameters) . ')';

    if (strlen($signature) > 110 && $parameters !== []) {
        $signature =
            "{$modifiers} function {$method->getName()}(\n        " . implode(",\n        ", $parameters) . ",\n    )";
    }

    $return = $method->getReturnType();

    return $signature . ($return === null ? '' : ": {$return}");
}

function apiConstantValue(mixed $value): string
{
    return match (true) {
        $value instanceof UnitEnum => '\\' . $value::class . '::' . $value->name,
        is_string($value) => "'" . addcslashes($value, "'\\") . "'",
        is_array($value) => $value === [] ? '[]' : '[…]',
        default => var_export($value, return: true),
    };
}

/**
 * `final readonly class Name extends \Parent implements \A, \B`: the interfaces a parent already has are left out.
 */
function apiDeclaration(ReflectionClass $class): string
{
    $kind = match (true) {
        $class->isEnum() => 'enum',
        $class->isInterface() => 'interface',
        $class->isTrait() => 'trait',
        default => 'class',
    };
    $modifiers = $kind === 'class' ? implode(' ', Reflection::getModifierNames($class->getModifiers())) : '';
    $declaration = ltrim("{$modifiers} {$kind} {$class->getShortName()}");
    $backing = $class->isEnum() ? new ReflectionEnum($class->getName())->getBackingType() : null;
    $declaration .= $backing === null ? '' : ": {$backing}";

    $parent = $class->getParentClass();
    $declaration .= $parent === false ? '' : ' extends \\' . $parent->getName();

    $names = [];
    foreach ($class->getInterfaces() as $interface) {
        $inherited = $parent !== false && $parent->implementsInterface($interface->getName());
        $enumBuiltIn = in_array($interface->getName(), [UnitEnum::class, BackedEnum::class], strict: true);
        if (!$inherited && !$enumBuiltIn) {
            $names[] = '\\' . $interface->getName();
        }
    }

    return $names === []
        ? $declaration
        : $declaration . ($class->isInterface() ? ' extends ' : ' implements ') . implode(', ', $names);
}

/**
 * The enum cases and public constants the type declares itself.
 *
 * @return list<string>
 */
function apiConstants(ReflectionClass $class): array
{
    $members = [];

    if ($class->isEnum()) {
        foreach (new ReflectionEnum($class->getName())->getCases() as $case) {
            $members[] = $case instanceof ReflectionEnumBackedCase
                ? "case {$case->getName()} = " . apiConstantValue($case->getBackingValue()) . ';'
                : "case {$case->getName()};";
        }
    }

    foreach ($class->getReflectionConstants(ReflectionClassConstant::IS_PUBLIC) as $constant) {
        if (
            $constant->getDeclaringClass()->getName() === $class->getName()
            && !$constant->isEnumCase()
            && !apiTaggedInternal($constant->getDocComment())
        ) {
            $type = $constant->getType();
            $members[] =
                'public const '
                . ($type === null ? '' : "{$type} ")
                . $constant->getName()
                . ' = '
                . apiConstantValue($constant->getValue())
                . ';';
        }
    }

    return $members;
}

/**
 * The public properties and methods the type declares itself; an enum's built-in methods are left out.
 *
 * @return list<string>
 */
function apiMembers(ReflectionClass $class): array
{
    $members = [];
    // Declared by the type itself, and promised: a member tagged @internal is left out like an Internal\ type.
    $own = static fn(ReflectionProperty|ReflectionMethod $member): bool => $member
        ->getDeclaringClass()
        ->getName() === $class->getName()
    && !apiTaggedInternal($member->getDocComment());

    // An enum's `name` and `value` are built in.
    $properties = $class->isEnum() ? [] : $class->getProperties(ReflectionProperty::IS_PUBLIC);
    foreach (array_filter($properties, $own) as $property) {
        $type = $property->getType();
        $members[] =
            implode(' ', Reflection::getModifierNames($property->getModifiers()))
            . ' '
            . ($type === null ? '' : "{$type} ")
            . '$'
            . $property->getName()
            . ';';
    }

    foreach (array_filter($class->getMethods(ReflectionMethod::IS_PUBLIC), $own) as $method) {
        if (!$class->isEnum() || !in_array($method->getName(), ['cases', 'from', 'tryFrom'], strict: true)) {
            $members[] = apiMethod($method) . ';';
        }
    }

    return $members;
}

/**
 * One type: its declaration, then what it declares itself, in source order.
 */
function apiType(ReflectionClass $class): string
{
    $members = [...apiConstants($class), ...apiMembers($class)];
    $summary = apiSummary($class->getDocComment());
    $block = apiDeclaration($class) . ($members === [] ? ' {}' : "\n{\n    " . implode("\n    ", $members) . "\n}");

    return "### `{$class->getShortName()}`\n\n" . ($summary === '' ? '' : "{$summary}\n\n") . "```php\n{$block}\n```\n";
}

/**
 * @return array<string, string> package => page
 */
function apiPages(string $root): array
{
    $pages = [];

    foreach (glob("{$root}/packages/*/composer.json") ?: [] as $manifest) {
        $directory = dirname($manifest);
        $package = basename($directory);
        /** @var array{autoload?: array{psr-4?: array<string, string>}} $composer */
        $composer = json_decode((string) file_get_contents($manifest), associative: true, flags: JSON_THROW_ON_ERROR);
        $namespaces = $composer['autoload']['psr-4'] ?? [];
        /** @var array<string, ReflectionClass<object>> $types */
        $types = [];

        foreach ($namespaces as $prefix => $path) {
            $base = "{$directory}/" . rtrim($path, '/');

            /** @var SplFileInfo $file */
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
                $base,
                FilesystemIterator::SKIP_DOTS,
            )) as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }

                $relative = substr($file->getPathname(), strlen($base) + 1, -4);
                $name = $prefix . str_replace('/', '\\', $relative);

                if (!class_exists($name) && !interface_exists($name) && !trait_exists($name) && !enum_exists($name)) {
                    continue;
                }

                /** @var class-string $name */
                $class = new ReflectionClass($name);
                if (!apiIsInternal($class)) {
                    $types[$class->getName()] = $class;
                }
            }
        }

        ksort($types);
        $byNamespace = [];
        foreach ($types as $class) {
            $byNamespace[$class->getNamespaceName()][] = apiType($class);
        }

        ksort($byNamespace);
        $body = '';
        foreach ($byNamespace as $namespace => $sections) {
            $body .= "## `{$namespace}`\n\n" . implode("\n", $sections) . "\n";
        }

        if ($body === '') {
            $body =
                "plumberphp/{$package} promises its command line, `vendor/bin/plumber-{$package}`, and no PHP API: every"
                . " class is in `Internal\\`. The [package page](/{$package}/) shows how to run it.\n";
        }

        $pages[$package] = <<<MD
            ---
            description: "Every public type and signature of plumberphp/{$package}, generated from the code."
            ---

            # plumberphp/{$package} API

            Generated from the code by `bin/api-surface.php`: every type the package promises
            ([Versioning](/reference/versioning)), with its public members and the first paragraph of its docblock. What
            a type inherits is listed on the page of the type it comes from.

            {$body}
            MD;
        $pages[$package] = rtrim($pages[$package]) . "\n";
    }

    ksort($pages);

    return $pages;
}

$pages = apiPages($root);
$directory = "{$root}/docs/reference/api";
$check = in_array('--check', $argv, strict: true);
$stale = [];

foreach ($pages as $package => $page) {
    $file = "{$directory}/{$package}.md";

    if ($check) {
        if (!is_file($file) || file_get_contents($file) !== $page) {
            $stale[] = "docs/reference/api/{$package}.md";
        }

        continue;
    }

    if (!is_dir($directory)) {
        mkdir($directory, recursive: true);
    }

    file_put_contents($file, $page);
}

foreach (glob("{$directory}/*.md") ?: [] as $file) {
    if (!array_key_exists(basename($file, '.md'), $pages)) {
        $stale[] = 'docs/reference/api/' . basename($file) . ' (no such package)';
    }
}

if ($stale !== []) {
    fwrite(
        STDERR,
        "The API reference doesn't match the code; run php bin/api-surface.php:\n  " . implode("\n  ", $stale) . "\n",
    );
    exit(1);
}

echo
    $check
        ? 'The API reference matches the code (' . count($pages) . ' packages).' . PHP_EOL
        : 'Wrote docs/reference/api/ (' . count($pages) . ' packages).' . PHP_EOL;
