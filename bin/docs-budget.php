<?php

declare(strict_types=1);

// Keeps the docs short and their code real (docs.yml runs it): `php bin/docs-budget.php [--list]`.
//
// - The pages' markdown source, frontmatter left out, is at most TOTAL words, and no page is over PAGE words. The API
//   reference bin/api-surface.php generates (docs/reference/api/) doesn't count, and neither does code a page
//   imports with `<<<`: only what is typed into the page. Blog posts (docs/blog/) keep the page limit but not the
//   total: the blog grows by a post at a time, the docs must not.
// - No ```php block typed into a page is over LINES lines: longer code is imported from an example, which runs.
// - Every `<<< @/examples/…` import names a file that exists in an example with tests, and its `#region`, if any, is
//   in that file.
//
// --list prints every page with its word count, longest first.

const TOTAL = 22_000;

const PAGE = 1_500;

const LINES = 15;

$root = dirname(__DIR__);

/** @return list<string> */
$pages = static function (string $root): array {
    $found = [];
    $directories = [
        "{$root}/docs",
        ...(glob("{$root}/packages/*/docs", GLOB_ONLYDIR) ?: []),
    ];

    foreach ($directories as $directory) {
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
            $directory,
            FilesystemIterator::SKIP_DOTS,
        )) as $file) {
            $path = substr($file->getPathname(), strlen($root) + 1);

            if (
                $file->getExtension() !== 'md'
                || str_starts_with($path, 'docs/.vitepress/')
                || str_starts_with($path, 'docs/media-src/')
                || str_starts_with($path, 'docs/reference/api/')
            ) {
                continue;
            }

            $found[] = $path;
        }
    }

    sort($found);

    return $found;
};

$errors = [];
$counts = [];

foreach ($pages($root) as $path) {
    $source = (string) file_get_contents("{$root}/{$path}");
    $body = (string) preg_replace('/\A---\R.*?\R---\R/s', '', $source, limit: 1);
    $words = preg_split('/\s+/', trim($body), flags: PREG_SPLIT_NO_EMPTY) ?: [];
    $counts[$path] = count($words);

    if ($counts[$path] > PAGE) {
        $errors[] = sprintf('%s has %s words, over the %s a page may have', $path, $counts[$path], PAGE);
    }

    $lines = preg_split('/\R/', $body) ?: [];
    // The open fence: its marker (``` or ~~~, '' when none is open), whether it is php, its first line, its length.
    $marker = '';
    $php = false;
    $opened = 0;
    $length = 0;

    foreach ($lines as $index => $line) {
        if ($marker === '') {
            $open = [];
            $import = [];

            if (preg_match('/^ {0,3}(`{3,}|~{3,})\s*(\S*)/', $line, $open) === 1) {
                $marker = $open[1];
                $php = str_starts_with($open[2], 'php');
                $opened = $index + 1;
                $length = 0;
            } elseif (preg_match('/^<<<\s+@\/(examples\/[^#{\s]+)(?:#([\w.-]+))?/', $line, $import) === 1) {
                $file = "{$root}/{$import[1]}";
                $example = explode('/', $import[1])[1] ?? '';
                $number = $index + 1;

                if (!is_file($file)) {
                    $errors[] = "{$path}:{$number} imports {$import[1]}, which doesn't exist";
                    continue;
                }

                if (!is_dir("{$root}/examples/{$example}/tests")) {
                    $errors[] = "{$path}:{$number} imports from examples/{$example}, which has no tests";
                }

                $region = $import[2] ?? '';
                $code = (string) file_get_contents($file);

                if (
                    $region !== ''
                    && (
                        preg_match('/^\s*(?:\/\/|#)\s*#?region\s+' . preg_quote($region, '/') . '\s*$/m', $code) !== 1
                        || preg_match('/^\s*(?:\/\/|#)\s*#?endregion\s+' . preg_quote($region, '/') . '\s*$/m', $code)
                        !== 1
                    )
                ) {
                    $errors[] = "{$path}:{$number} imports the region {$region} of {$import[1]}, which has no such region";
                }
            }

            continue;
        }

        if (str_starts_with(ltrim($line), $marker) && trim($line, characters: " \t`~") === '') {
            if ($php && $length > LINES) {
                $errors[] = sprintf(
                    '%s:%d has a %d-line php block, over %d: import it from an example instead',
                    $path,
                    $opened,
                    $length,
                    LINES,
                );
            }

            $marker = '';
            continue;
        }

        $length++;
    }
}

$total = array_sum(array_filter(
    $counts,
    static fn(string $path): bool => !str_starts_with($path, 'docs/blog/'),
    ARRAY_FILTER_USE_KEY,
));

if ($total > TOTAL) {
    $errors[] = sprintf('The docs have %s words, over the %s budget', number_format($total), number_format(TOTAL));
}

if (in_array('--list', $argv, strict: true)) {
    arsort($counts);

    foreach ($counts as $path => $count) {
        echo str_pad((string) $count, 6, ' ', STR_PAD_LEFT), ' ', $path, PHP_EOL;
    }
}

if ($errors !== []) {
    fwrite(STDERR, implode(PHP_EOL, $errors) . PHP_EOL);
    exit(1);
}

echo
    sprintf(
        '%d pages, %s words of %s; none over %s words, no typed php block over %d lines, every import resolves.',
        count($counts),
        number_format($total),
        number_format(TOTAL),
        number_format(PAGE),
        LINES,
    ) . PHP_EOL;
