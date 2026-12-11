<?php

declare(strict_types=1);

use Plumber\App;
use Plumber\Container\Container;
use Plumber\Database\Contract\DatabaseInterface;
use Plumber\Database\Database;
use Plumber\Database\Driver\Sqlite;
use Plumber\Database\ValueObject\Row;
use Plumber\Http\Exception\HttpException;
use Plumber\Http\Responder;
use Plumber\Middleware\JsonBodyParser;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

require __DIR__ . '/vendor/autoload.php';

// Built once per worker: nothing in here may hold per-request state.
$container = new Container();

// One SQLite file on the volume (DB_PATH). A write waits up to 5 seconds for another worker's lock.
$container->set(DatabaseInterface::class, static fn(): DatabaseInterface => new Database(new Sqlite(
    (string) getenv('DB_PATH'),
    [PDO::ATTR_TIMEOUT => 5],
)));

$app = new App($container, debug: filter_var(getenv('APP_DEBUG'), FILTER_VALIDATE_BOOL));
$app->middleware(JsonBodyParser::class);

// Fly's health check: answers only when the database on the volume does.
$app->get('/up', static function (DatabaseInterface $db): array {
    $db->fetchOne('SELECT 1')->expect('SQLite answers SELECT 1.');

    return ['status' => 'ok'];
});

$app->get('/notes', static fn(DatabaseInterface $db): array => array_map(
    static fn(Row $row): array => [
        'id' => $row->int('id'),
        'text' => $row->string('text'),
        'created_at' => $row->string('created_at'),
    ],
    $db->fetchAll(<<<'SQL'
        SELECT
          id,
          text,
          created_at
        FROM
          notes
        ORDER BY
          id DESC
        LIMIT
          50
        SQL),
));

// Writing needs the API_KEY secret: `Authorization: Bearer <key>`.
$app->post('/notes', static function (
    ServerRequestInterface $request,
    DatabaseInterface $db,
    Responder $respond,
): ResponseInterface {
    $key = (string) getenv('API_KEY');
    if ($key === '' || !hash_equals("Bearer {$key}", $request->getHeaderLine('authorization'))) {
        throw new HttpException(401, headers: ['www-authenticate' => 'Bearer']);
    }

    $body = $request->getParsedBody();
    $raw = is_array($body) ? $body['text'] ?? null : null;
    $text = is_string($raw) ? trim($raw) : '';
    if ($text === '' || mb_strlen($text) > 500) {
        return $respond->json(['errors' => ['text' => 'Between 1 and 500 characters.']], 422);
    }

    $db
        ->execute(
            <<<'SQL'
                INSERT INTO
                  notes (text)
                VALUES
                  (:text)
                SQL,
            ['text' => $text],
        )
        ->expect('A note has no constraint to break.');

    return $respond->json(['id' => (int) $db->lastInsertId(), 'text' => $text], 201);
});

return $app;
