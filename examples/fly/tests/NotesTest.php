<?php

declare(strict_types=1);

use Plumber\App;
use Plumber\Tests\Support\Requests;
use Psr\Http\Message\ResponseInterface;

/**
 * The Fly example is its own Composer project (examples/fly/vendor), so here its bootstrap runs on the root
 * autoloader: the one line that requires its own is dropped. Each call gets a fresh SQLite file with the schema.
 */
function flyApp(string $apiKey = 'ci-key'): App
{
    $file = tempnam(sys_get_temp_dir(), 'fly-notes-');
    expect($file)->toBeString();
    $db = new PDO("sqlite:{$file}");
    $db->exec((string) file_get_contents(__DIR__ . '/../database/schema.sql'));
    putenv("DB_PATH={$file}");
    putenv("API_KEY={$apiKey}");

    $source = (string) file_get_contents(__DIR__ . '/../bootstrap.php');
    $bootstrap = str_replace("require __DIR__ . '/vendor/autoload.php';", '', $source, $count);
    expect($count)->toBe(1);
    $script = tempnam(sys_get_temp_dir(), 'fly-bootstrap-');
    file_put_contents($script, $bootstrap);
    $app = require $script;
    unlink($script);

    return $app;
}

/**
 * @param array<array-key, mixed> $body
 */
function flyPost(App $app, array $body, string $authorization = 'Bearer ci-key'): ResponseInterface
{
    return $app->handle(
        Requests::json('POST', '/notes', $body)->withHeader('Authorization', $authorization),
    );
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

describe('the Fly example notes', function (): void {
    it('answers /up, the health check Fly polls, with ok', function (): void {
        $response = flyApp()->handle(Requests::make('GET', '/up'));

        expect($response->getStatusCode())->toBe(200);
        expect(Requests::decode($response))->toBe(['status' => 'ok']);
    });

    it('stores a note and lists it', function (): void {
        $app = flyApp();

        $created = flyPost($app, ['text' => '  hello  ']);

        expect($created->getStatusCode())->toBe(201);
        expect(Requests::decode($created)['text'])->toBe('hello');
        expect(Requests::decode($app->handle(Requests::make('GET', '/notes')))[0]['text'])->toBe('hello');
    });

    it('stores a note of 500 characters, counting characters and not bytes', function (string $text): void {
        $app = flyApp();

        expect(flyPost($app, ['text' => $text])->getStatusCode())->toBe(201);
        expect(Requests::decode($app->handle(Requests::make('GET', '/notes')))[0]['text'])->toBe($text);
    })->with([
        'ascii' => [str_repeat('x', 500)],
        'two-byte characters' => [str_repeat('é', 500)],
    ]);

    it('lists the newest 50 notes first', function (): void {
        $app = flyApp();
        foreach (range(1, 51) as $n) {
            expect(flyPost($app, ['text' => "note {$n}"])->getStatusCode())->toBe(201);
        }

        $texts = array_column(Requests::decode($app->handle(Requests::make('GET', '/notes'))), 'text');

        expect($texts)->toHaveCount(50);
        expect($texts[0])->toBe('note 51');
        expect($texts[49])->toBe('note 2');
    });

    it('answers 422, and stores nothing, when text is not a string of 1 to 500 characters', function (mixed $text): void {
        $app = flyApp();

        expect(flyPost($app, ['text' => $text])->getStatusCode())->toBe(422);
        expect(Requests::decode($app->handle(Requests::make('GET', '/notes'))))->toBe([]);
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

    it('needs the API key to write', function (string $authorization): void {
        $response = flyPost(flyApp(), ['text' => 'hi'], $authorization);

        expect($response->getStatusCode())->toBe(401);
        expect($response->getHeaderLine('www-authenticate'))->toBe('Bearer');
    })->with([
        'none' => [''],
        'wrong' => ['Bearer nope'],
        'another scheme' => ['Basic Y2kta2V5'],
    ]);
});
