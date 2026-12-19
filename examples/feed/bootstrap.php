<?php

declare(strict_types=1);

use Feed\ChunkedBody;
use Feed\ProductFeed;
use Plumber\App;
use Plumber\Container\Container;
use Plumber\Database\Contract\DatabaseInterface;
use Plumber\Database\Database;
use Plumber\Database\Driver\Sqlite;
use Plumber\Http\Message\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface as Request;

require __DIR__ . '/vendor/autoload.php';

// Built once per worker: nothing in here may hold per-request state. Settings are read now, at boot.
$dbPath = (string) getenv('DB_PATH');
$shopUrl = (string) getenv('FEED_SHOP_URL');

$container = new Container();
$container->set(DatabaseInterface::class, static fn(): DatabaseInterface => new Database(new Sqlite($dbPath, [
    PDO::ATTR_TIMEOUT => 5,
])));
$container->set(
    ProductFeed::class,
    static fn(Container $c): ProductFeed => new ProductFeed($c->make(DatabaseInterface::class), $shopUrl),
);

$app = new App($container, debug: filter_var(getenv('APP_DEBUG'), FILTER_VALIDATE_BOOL));

$app->get(
    '/up',
    /** @return array{status: string} */ static function (DatabaseInterface $db): array {
        $db->fetchOne('SELECT 1')->expect('SQLite answers SELECT 1');

        return ['status' => 'ok'];
    },
);

// The feed, streamed: headers and the opening tags at once, then the products batch by batch, for as long as the
// client takes to read them. Chrome saves it as a download, `curl -OJ` and `wget --content-disposition` as
// products.xml. Holds a PHP worker until the last byte, so size the pool for the downloads you expect at once.
// A client that sends back the ETag (or the Last-Modified) of a feed that hasn't changed gets a 304 instead: no body,
// no product read, no worker held. A HEAD request gets the headers alone: App drops the body unread.
// No .xml in the path: the image's Caddyfile gives *.xml paths a Cache-Control of its own, meant for static files.
// #region route
$app->get('/feeds/products', static function (Request $request, ProductFeed $feed): ResponseInterface {
    $version = $feed->version();
    if ($version->isKnownBy($request)) {
        return new Response(304, $version->headers());
    }

    // The download takes as long as the client reads: under FrankenPHP, max_execution_time counts wall-clock time,
    // and a slow line would hit it halfway through. So it gets 15 minutes, generous but a limit. PHP checks it only
    // once a write returns, and a write to a client that reads slowly or not at all may never return: the image's
    // Caddy stops writing at 15 minutes too (docker/caddy/write-timeout.caddyfile). A feed that needs longer is a file
    // (bin/build-feed.php). The limit is a setting of the worker, which keeps it for its next requests, so `finally`
    // puts it back however it ends.
    $limit = (int) ini_get('max_execution_time');
    /** @return Generator<int, string> */
    $chunks = static function () use ($feed, $limit): Generator {
        set_time_limit(900);
        try {
            yield from $feed->chunks();
        } finally {
            set_time_limit($limit);
        }
    };

    return new Response(
        headers: [
            'Content-Type' => 'application/xml; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="products.xml"',
            'X-Accel-Buffering' => 'no', // nginx in front: pass it on as it comes, don't collect it first
        ] + $version->headers(),
        body: new ChunkedBody($chunks()),
    );
});
// #endregion route

return $app;
