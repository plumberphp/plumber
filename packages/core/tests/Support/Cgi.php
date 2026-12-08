<?php

declare(strict_types=1);

namespace Plumber\Tests\Support;

use function dirname;
use function fclose;
use function fwrite;
use function getenv;
use function is_executable;
use function proc_close;
use function proc_open;
use function stream_get_contents;
use function test;

use const PHP_BINARY;

/**
 * Runs a script under php-cgi, a real SAPI: header() has an effect there and php://input carries the request body.
 */
final class Cgi
{
    /**
     * @param array<string, string> $env CGI variables (REQUEST_METHOD, CONTENT_LENGTH...) and anything the script reads
     * @param string $stdin the request body
     *
     * @return array{list<string>, string} the response headers and body
     */
    public static function run(string $script, array $env = [], string $stdin = ''): array
    {
        $cgi = dirname(PHP_BINARY) . '/php-cgi';
        if (!is_executable($cgi)) {
            // A skip would pass the header and body tests on a CI image that cannot run them.
            getenv('CI') === false
                ? test()->markTestSkipped('php-cgi is not available.')
                : test()->fail('php-cgi is not available, and CI must run the tests that need it.');
        }

        $process = proc_open(
            // php.ini-production (what CI and most images load) buffers 4096 bytes: early output would not start the response.
            [$cgi, '-d', 'output_buffering=0', $script],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            env_vars: $env + ['PATH' => (string) getenv('PATH')],
        );
        fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        proc_close($process);

        [$head, $content] = explode("\r\n\r\n", $out, 2) + ['', ''];

        return [array_values(array_filter(explode("\r\n", $head))), $content];
    }
}
