<?php

declare(strict_types=1);

// Every `Plumber\…` name in the docs surfaces must still exist: a class, interface, enum, trait, function or
// namespace (by Composer's PSR-4 map). Prints `file:line name` per dead reference; exit 1 if any.
// Usage: php .claude/skills/plumber-docs-sync/scripts/check-symbols.php [path…]  (default: every docs surface)
// The default skips docs/guide/upgrading.md: it names removed APIs on purpose. Pass it explicitly to check it.

// The checkout you run it from (a worktree too), else the one this script lives in.
$root = trim((string) shell_exec('git rev-parse --show-toplevel 2>/dev/null')) ?: dirname(__DIR__, 4);
$psr4 = (require $root . '/vendor/autoload.php')->getPrefixesPsr4();

$paths = array_slice($argv, 1)
?: [
    'README.md',
    'docs/index.md',
    'docs/guide',
    'docs/cookbook',
    'docs/reference',
    'docs/.vitepress/theme/magic-move',
    ...glob($root . '/packages/*/{docs,skills,README.md}', GLOB_BRACE),
];
$skip = $argc > 1 ? [] : [$root . '/docs/guide/upgrading.md'];

$files = [];
foreach ($paths as $path) {
    $path = str_starts_with($path, '/') ? $path : "$root/$path";
    if (is_file($path)) {
        $files[] = $path;
        continue;
    }
    if (!is_dir($path)) {
        continue; // a default surface that doesn't exist (yet)
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
        $path,
        FilesystemIterator::SKIP_DOTS,
    )) as $file) {
        if (preg_match('/\.(md|php)$/', $file->getFilename()) && !in_array($file->getPathname(), $skip, true)) {
            $files[] = $file->getPathname();
        }
    }
}

$exists = static function (string $name) use ($psr4): bool {
    $name = rtrim($name, '\\');
    if (
        class_exists($name)
        || interface_exists($name)
        || enum_exists($name)
        || trait_exists($name)
        || function_exists($name)
    ) {
        return true;
    }
    foreach ($psr4 as $prefix => $dirs) {
        if (str_starts_with($prefix, $name . '\\')) {
            return true;
        }
        if (str_starts_with($name . '\\', $prefix)) {
            $rest = str_replace('\\', '/', substr($name, strlen($prefix)));
            foreach ($dirs as $dir) {
                if (is_dir("$dir/$rest")) {
                    return true;
                }
            }
        }
    }
    return false;
};

$dead = 0;
foreach ($files as $file) {
    foreach (file($file) as $i => $line) {
        // `\\` in Markdown/JSON-escaped text counts as one backslash.
        preg_match_all('/Plumber(?:\\\\{1,2}[A-Z]\w*)+(\\\\{1,2})?/', str_replace('\\\\', '\\', $line), $m);
        foreach (array_unique($m[0]) as $name) {
            if (!$exists($name)) {
                $dead++;
                echo substr($file, strlen($root) + 1), ':', $i + 1, " $name\n";
            }
        }
    }
}

exit($dead > 0 ? 1 : 0);
