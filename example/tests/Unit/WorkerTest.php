<?php

declare(strict_types=1);

/**
 * Runs a worker script the way FrankenPHP does, up to $offered requests, and returns how many it served. The script
 * is copied next to a stub bootstrap.php (the real one needs a database) and runs with a frankenphp_handle_request()
 * double that counts the requests it is asked for and says "stop" after $offered of them.
 */
function exampleWorkerServed(string $worker, int $offered): int
{
    $dir = sys_get_temp_dir() . '/example-worker-' . bin2hex(random_bytes(4));
    mkdir($dir);
    copy($worker, "{$dir}/worker.php");
    file_put_contents(
        "{$dir}/bootstrap.php",
        '<?php require ' . var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ';'
            . ' return new class implements Psr\Http\Server\RequestHandlerInterface {'
            . ' public function handle(Psr\Http\Message\ServerRequestInterface $request):'
            . ' Psr\Http\Message\ResponseInterface { throw new LogicException("not reached"); } };',
    );
    file_put_contents(
        "{$dir}/frankenphp.php",
        <<<PHP
            <?php
            \$GLOBALS['served'] = 0;
            register_shutdown_function(static fn() => print \$GLOBALS['served']);

            function frankenphp_handle_request(callable \$handler): bool
            {
                return ++\$GLOBALS['served'] < {$offered};
            }
            PHP,
    );

    try {
        $process = proc_open(
            [PHP_BINARY, '-d', "auto_prepend_file={$dir}/frankenphp.php", "{$dir}/worker.php"],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        expect($process)->not->toBeFalse();
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        expect($stderr)->toBe('');

        return (int) $stdout;
    } finally {
        array_map(unlink(...), ["{$dir}/worker.php", "{$dir}/bootstrap.php", "{$dir}/frankenphp.php"]);
        rmdir($dir);
    }
}

describe('a shipped worker script', function (): void {
    // The docs recommend a recycle limit as the safety net of a long-lived worker: the examples are what people copy.
    it('recycles the worker after 10 000 requests', function (string $worker): void {
        expect(exampleWorkerServed($worker, offered: 25_000))->toBe(10_000);
    })->with([
        'example' => [__DIR__ . '/../../worker.php'],
        'fly' => [__DIR__ . '/../../../examples/fly/worker.php'],
    ]);
});
