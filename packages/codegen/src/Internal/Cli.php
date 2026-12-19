<?php

declare(strict_types=1);

namespace Plumber\Codegen\Internal;

/**
 * `plumber-codegen actions [--check] <source-dir> <target-dir> <namespace>`
 * `plumber-codegen routes [--check] <source-dir> <target-file>`
 *
 * The command line is the package's promise; this class is not.
 *
 * @internal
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
        $command = $argv[1] ?? '';
        $namespace = trim($argv[4] ?? '', '\\');

        $valid = match ($command) {
            'actions' => count($argv) === 5 && $namespace !== '',
            'routes' => count($argv) === 4,
            default => false,
        };
        if (!$valid) {
            fwrite(
                STDERR,
                "Usage: plumber-codegen actions [--check] <source-dir> <target-dir> <namespace>\n"
                . "       plumber-codegen routes [--check] <source-dir> <target-file>\n",
            );

            return 2;
        }

        $result = $namespace === ''
            ? new Routes()->generate($argv[2], $argv[3], $check)
            : new Actions()->generate($argv[2], $argv[3], $namespace, $check);

        if ($result->isErr()) {
            fwrite(STDERR, $result->unwrapErr()->message . "\n");

            return 1;
        }

        fwrite(
            STDOUT,
            ($check ? 'Up to date: ' : 'Generated ')
            . (is_int($written = $result->unwrap()) ? "{$written} route(s)" : count($written) . ' class(es)')
            . " in {$argv[3]}.\n",
        );

        return 0;
    }
}
