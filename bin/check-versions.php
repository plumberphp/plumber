<?php

declare(strict_types=1);

// One version for all packages (AGENTS.md): every packages/*/composer.json names the same branch alias, and every
// requirement on another package of this repository is ^<that minor>. plumberphp/result-php is versioned on its own.

$root = dirname(__DIR__);
$files = glob("{$root}/packages/*/composer.json");

if ($files === false || $files === []) {
    fwrite(STDERR, 'No packages/*/composer.json found.' . PHP_EOL);
    exit(1);
}

$aliases = [];
$requires = [];

foreach ($files as $file) {
    /** @var array{name: string, require?: array<string, string>, require-dev?: array<string, string>, extra?: array{branch-alias?: array{dev-main?: string}}} $package */
    $package = json_decode((string) file_get_contents($file), associative: true, flags: JSON_THROW_ON_ERROR);
    $path = substr($file, strlen($root) + 1);
    $aliases[$path] = $package['extra']['branch-alias']['dev-main'] ?? '(none)';
    $requires[$package['name']] = [$path, [...($package['require'] ?? []), ...($package['require-dev'] ?? [])]];
}

$alias = $aliases[array_key_first($aliases)];
$match = [];

if (count(array_unique($aliases)) !== 1 || preg_match('/^(\d+\.\d+)\.x-dev$/', $alias, $match) !== 1) {
    fwrite(
        STDERR,
        'Branch aliases differ or are malformed: '
        . json_encode($aliases, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)
        . PHP_EOL,
    );
    exit(1);
}

$expected = "^{$match[1]}";
$errors = [];

foreach ($requires as [$path, $constraints]) {
    foreach ($constraints as $name => $constraint) {
        if (!array_key_exists($name, $requires) || $constraint === $expected) {
            continue;
        }

        $errors[] = "{$path} requires {$name} {$constraint}, expected {$expected}";
    }
}

if ($errors !== []) {
    fwrite(STDERR, implode(PHP_EOL, $errors) . PHP_EOL);
    exit(1);
}

echo "All packages on {$alias}, inter-package constraints {$expected}." . PHP_EOL;
