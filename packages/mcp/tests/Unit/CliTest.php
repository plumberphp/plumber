<?php

declare(strict_types=1);

use NandorDudas\Plumber\App;
use NandorDudas\Plumber\Mcp\Cli;

/**
 * @return array{int|array{App, string}|null, string}
 */
function withStderr(Closure $run): array
{
    $stderr = fopen('php://memory', 'w+') ?: throw new LogicException();
    $result = $run($stderr);
    rewind($stderr);

    return [$result, (string) stream_get_contents($stderr)];
}

it('prints usage for --help', function (): void {
    [$status, $out] = withStderr(static fn($stderr): int => Cli::main(['plumber-mcp', '--help'], stderr: $stderr));

    expect($status)->toBe(0)->and($out)->toContain('Usage: plumber-mcp [path/to/bootstrap.php]');
});

it('fails for a missing bootstrap file', function (): void {
    [$status, $out] = withStderr(static fn($stderr): int => Cli::main(['plumber-mcp', '/no/such/bootstrap.php'], stderr: $stderr));

    expect($status)->toBe(1)->and($out)->toContain('/no/such/bootstrap.php not found');
});

it('fails for a bootstrap that does not return the App', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'bootstrap') ?: throw new LogicException();
    file_put_contents($file, '<?php return 42;');

    try {
        [$loaded, $out] = withStderr(static fn($stderr): ?array => Cli::load($file, $stderr));
    } finally {
        unlink($file);
    }

    expect($loaded)->toBeNull()->and($out)->toContain('returned int; it must return the NandorDudas\Plumber\App');
});

it('loads the App and swallows what the bootstrap prints', function (): void {
    ob_start();
    $loaded = Cli::load(__DIR__ . '/../Fixtures/bootstrap.php');
    $printed = ob_get_clean();

    expect($loaded[0] ?? null)->toBeInstanceOf(App::class)
        ->and($loaded[1] ?? '')->toEndWith('Fixtures/bootstrap.php')
        ->and($printed)->toBe('');
});

it('serves the app until its input ends', function (): void {
    // Files, not php://memory: the transport select()s on its input.
    $input = tempnam(sys_get_temp_dir(), 'mcp') ?: throw new LogicException();
    $stdin = fopen($input, 'w+') ?: throw new LogicException();
    // The transport closes its output when the input ends, so the responses are read back by path.
    $output = tempnam(sys_get_temp_dir(), 'mcp') ?: throw new LogicException();
    $stdout = fopen($output, 'w') ?: throw new LogicException();
    fwrite($stdin, json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
        'protocolVersion' => '2025-06-18',
        'capabilities' => (object) [],
        'clientInfo' => ['name' => 'test', 'version' => '1.0'],
    ]], JSON_THROW_ON_ERROR) . "\n");
    rewind($stdin);

    $status = Cli::main(['plumber-mcp', __DIR__ . '/../Fixtures/bootstrap.php'], $stdin, $stdout);
    $responses = (string) file_get_contents($output);
    unlink($output);
    unlink($input);

    expect($status)->toBe(0)->and($responses)->toContain('"name":"plumber-php"');
});
