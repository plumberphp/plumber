<?php

declare(strict_types=1);

namespace Plumber\Mcp\Internal;

use Mcp\Server\Transport\StdioTransport;
use Plumber\App;

/**
 * `plumber-mcp [--allow-production] [bootstrap.php]`: loads the app the bootstrap file returns and serves it over
 * MCP on STDIO. STDOUT carries JSON-RPC only; messages go to STDERR. An app that is not in debug mode is refused
 * unless --allow-production is given: send_request runs real requests, with real side effects.
 *
 * @internal run by bin/plumber-mcp
 */
final class Cli
{
    public const string USAGE = <<<'TEXT'
        Usage: plumber-mcp [--allow-production] [path/to/bootstrap.php]
        The file must return the Plumber\App. An app built without debug: true is refused unless
        --allow-production is given: send_request runs real requests against it.

        TEXT;

    /**
     * @param list<string> $argv
     * @param resource $stdin JSON-RPC requests, one per line
     * @param resource $stdout JSON-RPC responses
     * @param resource $stderr messages for the human
     */
    public static function main(array $argv, $stdin = STDIN, $stdout = STDOUT, $stderr = STDERR): int
    {
        $arguments = array_slice($argv, 1);
        $allowProduction = in_array('--allow-production', $arguments, strict: true);
        $arguments = array_values(array_diff($arguments, ['--allow-production']));
        $argument = $arguments[0] ?? 'bootstrap.php';
        if (str_starts_with($argument, '-')) {
            $help = in_array($argument, ['-h', '--help'], strict: true);
            fwrite($stderr, ($help ? '' : "plumber-mcp: unknown option {$argument}\n") . self::USAGE);

            return $help ? 0 : 2;
        }

        $app = self::load($argument, $stderr);
        if ($app === null) {
            return 1;
        }

        [$app, $path] = $app;
        if (!$app->debug && !$allowProduction) {
            fwrite($stderr, sprintf(
                'plumber-mcp: %s returned an app without debug: true, which looks like production, and send_request'
                . " would run real requests against it. Turn debug on for development (APP_DEBUG=1 in the server's env,"
                . " if the bootstrap reads it), or pass --allow-production.\n",
                $path,
            ));

            return 1;
        }

        return (int) McpServer::build($app, $path)->run(new StdioTransport($stdin, $stdout));
    }

    /**
     * @param resource $stderr
     *
     * @return ?array{App, string}
     */
    public static function load(string $file, $stderr = STDERR): ?array
    {
        $path = realpath($file);
        if ($path === false || !is_file($path)) {
            fwrite($stderr, "plumber-mcp: {$file} not found. Pass the path to the file that returns the App.\n");

            return null;
        }

        // A bootstrap that prints would corrupt the JSON-RPC stream.
        // @mago-expect analysis:mixed-assignment
        $app = Quiet::run(static fn(): mixed => require $path);

        if (!$app instanceof App) {
            fwrite($stderr, sprintf(
                "plumber-mcp: %s returned %s; it must return the Plumber\\App.\n",
                $path,
                get_debug_type($app),
            ));

            return null;
        }

        return [$app, $path];
    }
}
