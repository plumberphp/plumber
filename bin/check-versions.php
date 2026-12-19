<?php

declare(strict_types=1);

// One version for all packages (AGENTS.md): every packages/*/composer.json names the same branch alias, and every
// requirement on another package of this repository is ^<that minor>. plumberphp/result-php is versioned on its own.
// The docs that quote a constraint on one of these packages (guides, reference, diagrams, package docs, READMEs,
// skills) and the examples' composer.json files (a path repository's `*@dev` quotes none) name the current major and
// no later minor: ^1.0 stays right through 1.x, ^0.8 is stale once 1.0 is out.
// 0.x minors aren't compatible with each other, so there it has to be the current minor. docs/guide/upgrading.md
// quotes old versions on purpose and is skipped.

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

// `--tag <tag>` (release.yml): the tag's major.minor must be the one the packages' branch alias names, so v1.0.0 and
// v1.0.0-RC1 pass on 1.0.x-dev, while v0.9.0 and v1.1.0 fail until the alias moves. Nothing else is checked then.
$tagAt = array_search('--tag', $argv, strict: true);

if ($tagAt !== false) {
    $tag = $argv[$tagAt + 1] ?? '';
    $tagMinor = [];

    if (preg_match('/^v(\d+\.\d+)\.\d+(?:-[0-9A-Za-z.-]+)?$/', $tag, $tagMinor) !== 1) {
        fwrite(STDERR, "Tag '{$tag}' is not vMAJOR.MINOR.PATCH or vMAJOR.MINOR.PATCH-PRERELEASE." . PHP_EOL);
        exit(1);
    }

    if ($tagMinor[1] !== $match[1]) {
        fwrite(STDERR, "Tag {$tag} is on {$tagMinor[1]}, the packages' branch alias is {$alias}." . PHP_EOL);
        exit(1);
    }

    echo "Tag {$tag} matches the branch alias {$alias}." . PHP_EOL;
    exit(0);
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

[$major, $minor] = array_map(intval(...), explode('.', $match[1]));
$names = implode('|', array_map(static fn(string $name): string => preg_quote(
    $name,
    delimiter: '/',
), array_keys($requires)));
// `"plumberphp/core": "^1.0"`, `plumberphp/core` ^1.0, plumberphp/core:^1.0, and the packages table's core `^1.0`.
$mention = "/(?:(?:{$names})\\W{1,6}|\\bcore\\W{1,3})\\^(\\d+)\\.(\\d+)/";
$allowed = $major === 0 || $minor === 0 ? $expected : "^{$major}.0 to {$expected}";

/** @return list<string> */
$glob = static function (string $pattern, int $flags = 0): array {
    $paths = glob($pattern, $flags);

    return $paths === false ? [] : $paths;
};

$surfaces = [
    "{$root}/README.md",
    "{$root}/docs/index.md",
    ...$glob("{$root}/docs/diagrams/*.json"),
    ...$glob("{$root}/packages/*/README.md"),
    ...$glob("{$root}/examples/*/composer.json"),
];
$directories = [
    "{$root}/docs/guide",
    "{$root}/docs/reference",
    ...$glob("{$root}/packages/*/{docs,skills}", GLOB_BRACE | GLOB_ONLYDIR),
];

foreach ($directories as $directory) {
    /** @var SplFileInfo $file */
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
        $directory,
        FilesystemIterator::SKIP_DOTS,
    )) as $file) {
        if ($file->getExtension() !== 'md' || $file->getPathname() === "{$root}/docs/guide/upgrading.md") {
            continue;
        }

        $surfaces[] = $file->getPathname();
    }
}

foreach ($surfaces as $surface) {
    $path = substr($surface, strlen($root) + 1);
    $lines = file($surface, FILE_IGNORE_NEW_LINES);

    if ($lines === false) {
        $errors[] = "{$path} cannot be read";
        continue;
    }

    foreach ($lines as $index => $text) {
        preg_match_all($mention, $text, $found, PREG_SET_ORDER);

        foreach ($found as [, $quotedMajor, $quotedMinor]) {
            if (
                (int) $quotedMajor === $major
                && ($major === 0 ? (int) $quotedMinor === $minor : (int) $quotedMinor <= $minor)
            ) {
                continue;
            }

            $number = $index + 1;
            $errors[] = "{$path}:{$number} quotes ^{$quotedMajor}.{$quotedMinor}, expected {$allowed}";
        }
    }
}

if ($errors !== []) {
    fwrite(STDERR, implode(PHP_EOL, $errors) . PHP_EOL);
    exit(1);
}

$count = count($surfaces);
echo
    "All packages on {$alias}, inter-package constraints {$expected}; {$count} docs and example files quote no stale constraint."
        . PHP_EOL;
