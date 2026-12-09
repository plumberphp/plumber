<?php

declare(strict_types=1);

namespace Plumber\Mcp;

use Mcp\Server\Transport\StdioTransport;
use Plumber\App;

/**
 * `plumber-mcp [bootstrap.php]`: loads the app the bootstrap file returns and serves it over MCP on STDIO.
 * STDOUT carries JSON-RPC only; messages go to STDERR.
 */
final class Cli
{
    public const string USAGE = "Usage: plumber-mcp [path/to/bootstrap.php]\nThe file must return the Plumber\\App.\n";

    /**
     * @param list<string> $argv
     * @param resource $stdin JSON-RPC requests, one per line
     * @param resource $stdout JSON-RPC responses
     * @param resource $stderr messages for the human
     */
    public static function main(array $argv, $stdin = STDIN, $stdout = STDOUT, $stderr = STDERR): int
    {
        $argument = $argv[1] ?? 'bootstrap.php';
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
        ob_start();
        try {
            // @mago-expect analysis:mixed-assignment
            $app = (static fn(): mixed => require $path)();
        } finally {
            ob_end_clean();
        }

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
