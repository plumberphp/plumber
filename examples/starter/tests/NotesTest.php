<?php

declare(strict_types=1);

use Plumber\App;
use Plumber\Http\Factory\HttpFactory;
use Plumber\Http\Message\Stream;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * The app bootstrap.php returns, on the autoloader these tests already run on: the starter's own, or the monorepo's
 * when its suite runs them. The one line that requires vendor/autoload.php is dropped, so either works. Each call
 * gets a fresh SQLite file with the schema.
 */
function starterApp(string $apiKey = 'ci-key'): App
{
    $file = tempnam(sys_get_temp_dir(), 'starter-notes-');
    expect($file)->toBeString();
    $db = new PDO("sqlite:{$file}");
    $db->exec((string) file_get_contents(__DIR__ . '/../database/schema.sql'));
    putenv("DB_PATH={$file}");
    putenv("API_KEY={$apiKey}");

    $source = (string) file_get_contents(__DIR__ . '/../bootstrap.php');
    $bootstrap = str_replace("require __DIR__ . '/vendor/autoload.php';", '', $source, $count);
    expect($count)->toBe(1);
    $script = tempnam(sys_get_temp_dir(), 'starter-bootstrap-');
    file_put_contents($script, $bootstrap);
    $app = require $script;
    unlink($script);

    return $app;
}

/**
 * @param array<string, string> $headers
 */
function starterRequest(string $method, string $uri, array $headers = [], ?string $body = null): Request
{
    $request = new HttpFactory()->createServerRequest($method, $uri);
    foreach ($headers as $name => $value) {
        $request = $request->withHeader($name, $value);
    }

    return $body === null ? $request : $request->withBody(Stream::fromString($body));
}

/** @return array<array-key, mixed> */
function starterDecode(Response $response): array
{
    /** @var array<array-key, mixed> */
    return json_decode((string) $response->getBody(), associative: true, flags: JSON_THROW_ON_ERROR);
}

/**
 * @param array<array-key, mixed> $body
 */
function starterPost(App $app, array $body, string $authorization = 'Bearer ci-key'): Response
{
    return $app->handle(starterRequest('POST', '/notes', [
        'Content-Type' => 'application/json',
        'Authorization' => $authorization,
    ], json_encode($body, JSON_THROW_ON_ERROR)));
}

/**
 * Runs bin/migrate.php as docker/entrypoint.d/50-migrate.sh does on every start, with $env as its environment, plus
 * PHP's own settings (PHP_*, PHPRC): a container's php.ini interpolates them (`memory_limit = ${PHP_MEMORY_LIMIT}`) and
 * warns on stderr when they are missing.
 * The script requires vendor/autoload.php next to it: it runs from a copy of the project's bin/ and database/, with a
 * vendor/autoload.php that loads the autoloader these tests run on.
 *
 * @param array<string, string> $env
 * @return array{int, string, string} exit code, stdout, stderr
 */
function starterMigrate(array $env): array
{
    $autoload = dirname((string) new ReflectionClass(Composer\Autoload\ClassLoader::class)->getFileName(), 2) . '/autoload.php';
    $dir = sys_get_temp_dir() . '/starter-migrate-' . bin2hex(random_bytes(4));
    foreach (['bin', 'database', 'vendor'] as $folder) {
        mkdir("{$dir}/{$folder}", recursive: true);
    }
    copy(__DIR__ . '/../bin/migrate.php', "{$dir}/bin/migrate.php");
    copy(__DIR__ . '/../database/schema.sql', "{$dir}/database/schema.sql");
    file_put_contents("{$dir}/vendor/autoload.php", '<?php require ' . var_export($autoload, true) . ';');

    $php = array_filter(getenv(), static fn(string $name): bool => str_starts_with($name, 'PHP'), ARRAY_FILTER_USE_KEY);

    try {
        $process = proc_open(
            [PHP_BINARY, "{$dir}/bin/migrate.php"],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            env_vars: $env + $php,
        );
        expect($process)->not->toBeFalse();
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    } finally {
        array_map(unlink(...), ["{$dir}/bin/migrate.php", "{$dir}/database/schema.sql", "{$dir}/vendor/autoload.php"]);
        array_map(rmdir(...), ["{$dir}/bin", "{$dir}/database", "{$dir}/vendor", $dir]);
    }
}

afterEach(function (): void {
    // The test's $app is gone by now, so its SQLite file (and WAL/SHM files, if a handle outlived it) can go.
    $file = getenv('DB_PATH');
    if (is_string($file)) {
        array_map(unlink(...), array_filter([$file, "{$file}-wal", "{$file}-shm"], file_exists(...)));
    }

    putenv('DB_PATH');
    putenv('API_KEY');
});

describe('the starter notes', function (): void {
    it('answers /up, the health check Fly polls, with ok', function (): void {
        $response = starterApp()->handle(starterRequest('GET', '/up'));

        expect($response->getStatusCode())->toBe(200);
        expect(starterDecode($response))->toBe(['status' => 'ok']);
    });

    // #region first-test
    it('stores a note and lists it', function (): void {
        $app = starterApp();

        $created = starterPost($app, ['text' => '  hello  ']);

        expect($created->getStatusCode())->toBe(201);
        expect(starterDecode($created)['text'])->toBe('hello');
        expect(starterDecode($app->handle(starterRequest('GET', '/notes')))[0]['text'])->toBe('hello');
    });
    // #endregion first-test

    it('stores a note of 500 characters, counting characters and not bytes', function (string $text): void {
        $app = starterApp();

        expect(starterPost($app, ['text' => $text])->getStatusCode())->toBe(201);
        expect(starterDecode($app->handle(starterRequest('GET', '/notes')))[0]['text'])->toBe($text);
    })->with([
        'ascii' => [str_repeat('x', 500)],
        'two-byte characters' => [str_repeat('é', 500)],
    ]);

    it('lists the newest 50 notes first', function (): void {
        $app = starterApp();
        foreach (range(1, 51) as $n) {
            expect(starterPost($app, ['text' => "note {$n}"])->getStatusCode())->toBe(201);
        }

        $texts = array_column(starterDecode($app->handle(starterRequest('GET', '/notes'))), 'text');

        expect($texts)->toHaveCount(50);
        expect($texts[0])->toBe('note 51');
        expect($texts[49])->toBe('note 2');
    });

    it('answers 422, and stores nothing, when text is not a string of 1 to 500 characters', function (mixed $text): void {
        $app = starterApp();

        expect(starterPost($app, ['text' => $text])->getStatusCode())->toBe(422);
        expect(starterDecode($app->handle(starterRequest('GET', '/notes'))))->toBe([]);
    })->with([
        'missing' => [null],
        'empty' => [''],
        'blank' => ['   '],
        'too long' => [str_repeat('x', 501)],
        'a list' => [['x']],
        'an object' => [['a' => 1]],
        'a number' => [12],
        'a boolean' => [true],
    ]);

    // The entrypoint migrates on every start, so the second start finds the table, and the notes, on the volume.
    it('migrates again on a restart: the schema is safe to re-run and keeps the notes', function (): void {
        $app = starterApp();
        expect(starterPost($app, ['text' => 'kept'])->getStatusCode())->toBe(201);

        [$exit, $stdout, $stderr] = starterMigrate(['DB_PATH' => (string) getenv('DB_PATH')]);

        expect($stderr)->toBe('');
        expect($exit)->toBe(0);
        expect($stdout)->toBe('Schema applied to ' . getenv('DB_PATH') . "\n");
        expect(array_column(starterDecode($app->handle(starterRequest('GET', '/notes'))), 'text'))->toBe(['kept']);
    });

    it('creates the database file and its table on the first start', function (): void {
        $file = sys_get_temp_dir() . '/starter-first-start-' . bin2hex(random_bytes(4)) . '.sqlite';

        try {
            [$exit, , $stderr] = starterMigrate(['DB_PATH' => $file]);

            expect($stderr)->toBe('');
            expect($exit)->toBe(0);
            $tables = new PDO("sqlite:{$file}")->query("SELECT name FROM sqlite_master WHERE type = 'table'");
            expect($tables === false ? null : $tables->fetchAll(PDO::FETCH_COLUMN))->toBe(['notes']);
        } finally {
            array_map(unlink(...), array_filter([$file, "{$file}-wal", "{$file}-shm"], file_exists(...)));
        }
    });

    it('stops the start, with a message, when DB_PATH is not set', function (): void {
        [$exit, $stdout, $stderr] = starterMigrate([]);

        expect($exit)->toBe(1);
        expect($stdout)->toBe('');
        expect($stderr)->toContain('Set DB_PATH');
    });

    it('needs the API key to write', function (string $authorization): void {
        $response = starterPost(starterApp(), ['text' => 'hi'], $authorization);

        expect($response->getStatusCode())->toBe(401);
        expect($response->getHeaderLine('www-authenticate'))->toBe('Bearer');
    })->with([
        'none' => [''],
        'wrong' => ['Bearer nope'],
        'another scheme' => ['Basic Y2kta2V5'],
    ]);

    // `curl -d` sends a form content type, so a JSON body without the JSON header reaches the handler as a form
    // field: PHP finds no `text` in it, and the parsed body stays empty (docs/guide/getting-started.md says so).
    it('answers each failure with its status and a JSON error', function (): void {
        $app = starterApp();
        $auth = ['Authorization' => 'Bearer ci-key'];
        $json = $auth + ['Content-Type' => 'application/json'];
        $answer = static fn(Response $response): array => [
            $response->getStatusCode(),
            (string) $response->getBody(),
        ];
        $send = static fn(string $method, string $uri, array $headers = [], ?string $body = null): array => $answer(
            $app->handle(starterRequest($method, $uri, $headers, $body)),
        );
        $invalid = [422, '{"errors":{"text":"Between 1 and 500 characters."}}'];

        expect($send('POST', '/notes'))
            ->toBe([401, '{"error":"Unauthorized"}'])
            ->and($send('POST', '/notes', $json, '{"text": "  "}'))
            ->toBe($invalid)
            ->and($send('POST', '/notes', $json, '{"text": "' . str_repeat('x', 501) . '"}'))
            ->toBe($invalid)
            ->and($send('POST', '/notes', $json, '{"text":'))
            ->toBe([400, '{"error":"Malformed or too deeply nested JSON request body."}'])
            ->and($send('POST', '/notes', $auth, '{"text": "hi"}'))
            ->toBe($invalid)
            ->and($send('DELETE', '/notes'))
            ->toBe([405, '{"error":"Method Not Allowed"}'])
            ->and($app->handle(starterRequest('DELETE', '/notes'))->getHeaderLine('Allow'))
            ->toBe('GET, HEAD, POST')
            ->and($send('GET', '/nope'))
            ->toBe([404, '{"error":"Not Found"}']);
    });
});
