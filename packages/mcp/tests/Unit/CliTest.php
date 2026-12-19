<?php

declare(strict_types=1);

use Plumber\App;
use Plumber\Http\Enum\FileMode;
use Plumber\Http\Enum\PhpStream;
use Plumber\Mcp\Internal\Cli;

/**
 * @return array{int|array{App, string}|null, string}
 */
function mcpWithStderr(Closure $run): array
{
    $stderr = fopen(PhpStream::Memory->value, FileMode::ReadWriteTruncate->value) ?: throw new LogicException();
    $result = $run($stderr);
    rewind($stderr);

    return [$result, (string) stream_get_contents($stderr)];
}

/**
 * Loads a bootstrap made of $body, then reports the output buffer level before and after and what PHP complained about.
 *
 * @return array{loaded: ?array{App, string}, before: int, after: int, errors: list<string>, thrown: ?Throwable}
 */
function mcpLoadBootstrap(string $body): array
{
    $file = tempnam(sys_get_temp_dir(), 'bootstrap') ?: throw new LogicException();
    file_put_contents($file, "<?php\n{$body}\nreturn new Plumber\\App(new Plumber\\Container\\Container());\n");
    $errors = [];
    $loaded = $thrown = null;
    $before = ob_get_level();

    set_error_handler(static function (int $severity, string $message) use (&$errors): bool {
        $errors[] = $message;

        return true;
    });
    try {
        $loaded = Cli::load($file);
    } catch (Throwable $e) {
        $thrown = $e;
    } finally {
        restore_error_handler();
        unlink($file);
    }
    $after = ob_get_level();

    // Whatever the bootstrap left open must not leak into the next test.
    while (ob_get_level() > $before) {
        ob_end_clean();
    }

    return ['loaded' => $loaded, 'before' => $before, 'after' => $after, 'errors' => $errors, 'thrown' => $thrown];
}

it('prints usage for -h and --help', function (string $flag): void {
    [$status, $out] = mcpWithStderr(static fn($stderr): int => Cli::main(['plumber-mcp', $flag], stderr: $stderr));

    expect($status)->toBe(0)->and($out)->toContain('Usage: plumber-mcp [--allow-production] [path/to/bootstrap.php]');
})->with(['-h', '--help']);

it('rejects an unknown option with the usage, not as a missing bootstrap file', function (string $flag): void {
    [$status, $out] = mcpWithStderr(static fn($stderr): int => Cli::main(['plumber-mcp', $flag], stderr: $stderr));

    expect($status)->toBe(2)
        ->and($out)->toContain("unknown option {$flag}")
        ->and($out)->toContain('Usage: plumber-mcp [--allow-production] [path/to/bootstrap.php]')
        ->and($out)->not->toContain('not found');
})->with(['--version', '-v']);

it('says it looked for bootstrap.php when the current directory has none', function (): void {
    $previous = getcwd() ?: throw new LogicException();
    $empty = sys_get_temp_dir() . '/plumber-mcp-' . bin2hex(random_bytes(4));
    mkdir($empty);

    chdir($empty);
    try {
        [$status, $out] = mcpWithStderr(static fn($stderr): int => Cli::main(['plumber-mcp'], stderr: $stderr));
    } finally {
        chdir($previous);
        rmdir($empty);
    }

    expect($status)->toBe(1)->and($out)->toContain('plumber-mcp: bootstrap.php not found');
});

it('fails for a missing bootstrap file', function (): void {
    [$status, $out] = mcpWithStderr(static fn($stderr): int => Cli::main(['plumber-mcp', '/no/such/bootstrap.php'], stderr: $stderr));

    expect($status)->toBe(1)->and($out)->toContain('/no/such/bootstrap.php not found');
});

it('fails for a bootstrap that does not return the App', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'bootstrap') ?: throw new LogicException();
    file_put_contents($file, '<?php return 42;');

    try {
        [$loaded, $out] = mcpWithStderr(static fn($stderr): ?array => Cli::load($file, $stderr));
    } finally {
        unlink($file);
    }

    expect($loaded)->toBeNull()->and($out)->toContain('returned int; it must return the Plumber\App');
});

it('loads the App and swallows what the bootstrap prints', function (): void {
    ob_start();
    $loaded = Cli::load(__DIR__ . '/../Fixtures/bootstrap.php');
    $printed = ob_get_clean();

    expect($loaded[0] ?? null)->toBeInstanceOf(App::class)
        ->and($loaded[1] ?? '')->toEndWith('Fixtures/bootstrap.php')
        ->and($printed)->toBe('');
});

it('leaves the output buffer level as it found it, whatever the bootstrap does with buffers', function (string $body): void {
    $result = mcpLoadBootstrap($body);

    expect($result['loaded'][0] ?? null)->toBeInstanceOf(App::class)
        ->and($result['after'])->toBe($result['before'])
        ->and($result['errors'])->toBe([]);
})->with([
    'opens one and leaves it open' => ["ob_start(); echo 'x';"],
    'closes the one Cli opened' => ['ob_end_clean();'],
    'opens two and leaves them open' => ['ob_start(); ob_start();'],
]);

it('cleans up after a bootstrap that throws, and lets the defect through', function (): void {
    $result = mcpLoadBootstrap("ob_start(); throw new RuntimeException('boom');");

    expect($result['thrown'])->toBeInstanceOf(RuntimeException::class)
        ->and($result['thrown']?->getMessage())->toBe('boom')
        ->and($result['after'])->toBe($result['before']);
});

it('refuses an app without debug, which looks like production, unless --allow-production is given', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'bootstrap') ?: throw new LogicException();
    file_put_contents($file, "<?php\nreturn new Plumber\\App(new Plumber\\Container\\Container());\n");
    $input = tempnam(sys_get_temp_dir(), 'mcp') ?: throw new LogicException();
    $stdin = fopen($input, FileMode::Read->value) ?: throw new LogicException(); // empty: the server stops at once
    $output = tempnam(sys_get_temp_dir(), 'mcp') ?: throw new LogicException();
    $stdout = fopen($output, FileMode::WriteTruncate->value) ?: throw new LogicException();

    try {
        [$refused, $out] = mcpWithStderr(static fn($stderr): int => Cli::main(['plumber-mcp', $file], $stdin, $stdout, $stderr));
        [$served] = mcpWithStderr(
            static fn($stderr): int => Cli::main(['plumber-mcp', '--allow-production', $file], $stdin, $stdout, $stderr),
        );
    } finally {
        array_map(unlink(...), [$file, $input, $output]);
    }

    expect($refused)->toBe(1)
        ->and($out)->toContain('without debug: true')
        ->and($out)->toContain('--allow-production')
        ->and($served)->toBe(0);
});

it('serves the app until its input ends', function (): void {
    // Files, not php://memory: the transport select()s on its input.
    $input = tempnam(sys_get_temp_dir(), 'mcp') ?: throw new LogicException();
    $stdin = fopen($input, FileMode::ReadWriteTruncate->value) ?: throw new LogicException();
    // The transport closes its output when the input ends, so the responses are read back by path.
    $output = tempnam(sys_get_temp_dir(), 'mcp') ?: throw new LogicException();
    $stdout = fopen($output, FileMode::WriteTruncate->value) ?: throw new LogicException();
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
