<?php

declare(strict_types=1);

namespace Plumber\Codegen;

/**
 * `plumber-codegen actions [--check] <source-dir> <target-dir> <namespace>`
 */
final class Cli
{
    /**
     * @param list<string> $argv
     *
     * @return int exit code
     */
    public static function main(array $argv): int
    {
        $check = in_array('--check', $argv, true);
        $argv = array_values(array_diff($argv, ['--check']));
        $namespace = trim($argv[4] ?? '', '\\');

        if (($argv[1] ?? '') !== 'actions' || count($argv) !== 5 || $namespace === '') {
            fwrite(STDERR, "Usage: plumber-codegen actions [--check] <source-dir> <target-dir> <namespace>\n");

            return 2;
        }

        $result = new Actions()->generate($argv[2], $argv[3], $namespace, $check);

        if ($result->isErr()) {
            fwrite(STDERR, $result->unwrapErr()->message . "\n");

            return 1;
        }

        fwrite(
            STDOUT,
            ($check ? 'Up to date: ' : 'Generated ') . count($result->unwrap()) . " class(es) in {$argv[3]}.\n",
        );

        return 0;
    }
}
