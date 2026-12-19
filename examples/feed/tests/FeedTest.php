<?php

declare(strict_types=1);

use Feed\ChunkedBody;
use Feed\FeedVersion;
use Feed\ProductFeed;
use Plumber\App;
use Plumber\Database\Contract\DatabaseInterface;
use Plumber\Database\Database;
use Plumber\Database\Driver\Sqlite;
use Plumber\Tests\Support\Requests;

/**
 * A fresh SQLite file with the schema and $rows products, ids 1 to $rows.
 *
 * @param ?Closure(int): string $title
 *
 * @return array{DatabaseInterface, string} the database and its file
 */
function feedDatabase(int $rows, ?Closure $title = null): array
{
    $path = (string) tempnam(sys_get_temp_dir(), 'feed-');
    $pdo = new Sqlite($path)->connect();
    $pdo->exec((string) file_get_contents(__DIR__ . '/../database/schema.sql'));
    $insert = $pdo->prepare(
        "INSERT INTO products (sku, title, description, price_minor, currency, stock) VALUES (?, ?, 'd', ?, 'EUR', ?)",
    );
    $pdo->beginTransaction();
    for ($n = 1; $n <= $rows; $n++) {
        $insert->execute([sprintf('SKU-%08d', $n), $title === null ? "Product {$n}" : $title($n), 1_000 + $n, $n % 2]);
    }

    $pdo->commit();

    return [new Database(new Sqlite($path)), $path];
}

function feedXml(ProductFeed $feed): SimpleXMLElement
{
    $xml = simplexml_load_string(implode('', iterator_to_array($feed->chunks(), preserve_keys: false)));
    expect($xml)->toBeInstanceOf(SimpleXMLElement::class);

    return $xml;
}

describe('ProductFeed', function (): void {
    it('lists every product once, in id order, across batch boundaries', function (int $rows): void {
        [$db] = feedDatabase($rows);

        $items = feedXml(new ProductFeed($db, 'https://shop.example', batch: 3))->channel->item;

        expect(count($items))->toBe($rows);
        $ids = [];
        foreach ($items as $item) {
            $ids[] = (string) $item->children('g', true)->id;
        }
        $expected = $rows === 0 ? [] : array_map(static fn(int $n): string => sprintf('SKU-%08d', $n), range(1, $rows));
        expect($ids)->toBe($expected);
    })->with([
        'none' => [0],
        'less than a batch' => [2],
        'exactly three batches' => [9],
        'a batch and a bit' => [10],
    ]);

    it('writes the Google Merchant fields of an item', function (): void {
        [$db] = feedDatabase(1);

        $item = feedXml(new ProductFeed($db, 'https://shop.example'))->channel->item[0];
        $g = $item->children('g', true);

        expect((string) $item->title)->toBe('Product 1');
        expect((string) $item->link)->toBe('https://shop.example/products/SKU-00000001');
        expect((string) $g->price)->toBe('10.01 EUR');
        expect((string) $g->availability)->toBe('in_stock');
    });

    it('escapes markup, and drops what XML 1.0 forbids, so the feed always parses', function (): void {
        [$db] = feedDatabase(3, static fn(int $n): string => match ($n) {
            1 => 'Bolts & nuts <M8> "zinc"',
            2 => "Bell\x07 and\x00 null",
            3 => "Broken \xC3\x28 UTF-8, 🚀 kept",
        });

        $titles = array_map(
            static fn(SimpleXMLElement $item): string => (string) $item->title,
            iterator_to_array(feedXml(new ProductFeed($db, 'https://shop.example'))->channel->item, preserve_keys: false),
        );

        expect($titles)->toBe(['Bolts & nuts <M8> "zinc"', 'Bell and null', 'Broken ?( UTF-8, 🚀 kept']);
    });

    it('hands over the opening tags before it runs a query', function (): void {
        [$db] = feedDatabase(1);
        $chunks = new ProductFeed($db, 'https://shop.example')->chunks();
        $db->execute('DROP TABLE products')->expect('the table goes');

        expect($chunks->current())->toContain('<channel>')->not->toContain('<item>');
        expect(fn() => $chunks->next())->toThrow(PDOException::class);
    });

    it('keeps memory flat whatever the number of rows', function (): void {
        [$db] = feedDatabase(30_000);
        $feed = new ProductFeed($db, 'https://shop.example', batch: 500);
        memory_reset_peak_usage();
        $before = memory_get_usage();

        $bytes = 0;
        foreach ($feed->chunks() as $chunk) {
            $bytes += strlen($chunk);
        }

        expect($bytes)->toBeGreaterThan(5_000_000);
        expect(memory_get_peak_usage() - $before)->toBeLessThan(2_000_000);
    });
});

describe('ChunkedBody', function (): void {
    it('returns at most the length asked for, and every byte once', function (): void {
        $body = new ChunkedBody(new ArrayIterator(['abcde', '', 'fg']), static fn(): null => null, static fn(): bool => false);

        $reads = [];
        while (!$body->eof()) {
            $reads[] = $body->read(2);
        }

        // The end shows only once the iterator is asked for more: one last empty read, as PSR-7 allows.
        expect($reads)->toBe(['ab', 'cd', 'e', 'fg', '']);
    });

    it('flushes what went out before it asks for the next piece, never before the first', function (): void {
        $log = [];
        $chunks = (static function () use (&$log): Generator {
            $log[] = 'make 1';
            yield 'one';
            $log[] = 'make 2';
            yield 'two';
        })();
        $body = new ChunkedBody(
            $chunks,
            static function () use (&$log): void {
                $log[] = 'flush';
            },
            static fn(): bool => false,
            firstFlushAt: 0,
        );

        expect($body->getContents())->toBe('onetwo');
        expect($log)->toBe(['make 1', 'flush', 'make 2', 'flush']);
    });

    it('holds the first flush until enough bytes went out for a proxy to decide to compress', function (): void {
        $flushes = 0;
        $body = new ChunkedBody(
            new ArrayIterator(['<rss>', str_repeat('x', 600), '</rss>']),
            static function () use (&$flushes): void {
                $flushes++;
            },
            static fn(): bool => false,
            firstFlushAt: 512,
        );

        $seen = [];
        while (!$body->eof()) {
            $body->read(8_192);
            $seen[] = $flushes;
        }

        // '<rss>' (5 bytes) goes out unflushed; the 600 bytes after it reach 512, and from then on every piece flushes.
        expect($seen)->toBe([0, 0, 1, 2]);
    });

    it('stops asking for pieces once the client is gone', function (): void {
        $made = 0;
        $chunks = (static function () use (&$made): Generator {
            while (true) {
                $made++;
                yield 'x';
            }
        })();
        $body = new ChunkedBody(
            $chunks,
            static fn(): null => null,
            static function () use (&$made): bool {
                return $made >= 3; // by reference: an arrow function would see the 0 it was made with
            },
            firstFlushAt: 0,
        );

        expect($body->getContents())->toBe('xxx');
        expect($made)->toBe(3);
        expect($body->eof())->toBeTrue();
    });

    it('is a read-only stream of unknown size', function (): void {
        $body = new ChunkedBody(new ArrayIterator([]), static fn(): null => null, static fn(): bool => false);

        expect($body->getSize())->toBeNull();
        expect($body->isSeekable())->toBeFalse();
        expect($body->isWritable())->toBeFalse();
        expect($body->isReadable())->toBeTrue();
        expect((string) $body)->toBe('');
        expect($body->eof())->toBeTrue();
        expect(fn() => $body->write('x'))->toThrow(RuntimeException::class);
        expect(fn() => $body->seek(0))->toThrow(RuntimeException::class);
        $body->close();
        expect($body->isReadable())->toBeFalse();
    });
});

/**
 * The example is its own Composer project (examples/feed/vendor), so here its bootstrap runs on the root autoloader:
 * the one line that requires its own is dropped. Its settings are read at boot, then put back.
 */
function feedApp(string $path): App
{
    $env = ['DB_PATH' => $path, 'FEED_SHOP_URL' => 'https://shop.example'];
    $saved = array_map(getenv(...), array_combine(array_keys($env), array_keys($env)));
    foreach ($env as $name => $value) {
        putenv("{$name}={$value}");
    }

    $source = (string) file_get_contents(__DIR__ . '/../bootstrap.php');
    $bootstrap = str_replace("require __DIR__ . '/vendor/autoload.php';", '', $source, $count);
    expect($count)->toBe(1);
    $script = (string) tempnam(sys_get_temp_dir(), 'feed-bootstrap-');
    file_put_contents($script, $bootstrap);

    try {
        return require $script;
    } finally {
        unlink($script);
        foreach ($saved as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
    }
}

describe('GET /feeds/products', function (): void {
    it('answers a download of unknown length, and puts the time limit back when it ends', function (): void {
        [, $path] = feedDatabase(5);
        set_time_limit(300);

        try {
            $response = feedApp($path)->handle(Requests::make('GET', '/feeds/products'));

            expect($response->getStatusCode())->toBe(200);
            expect($response->getHeaderLine('Content-Type'))->toBe('application/xml; charset=utf-8');
            expect($response->getHeaderLine('Content-Disposition'))->toBe('attachment; filename="products.xml"');
            expect($response->hasHeader('Content-Length'))->toBeFalse();
            expect($response->getBody()->getSize())->toBeNull();

            $xml = simplexml_load_string($response->getBody()->getContents());
            expect($xml)->toBeInstanceOf(SimpleXMLElement::class);
            expect(count($xml->channel->item))->toBe(5);
            expect(ini_get('max_execution_time'))->toBe('300');
        } finally {
            set_time_limit(0);
        }
    });
});

describe('the download\'s time limit', function (): void {
    it('is one of its own while the feed streams, generous but never none, and the old one after', function (int $limit): void {
        [, $path] = feedDatabase(5);
        set_time_limit($limit);

        try {
            $body = feedApp($path)->handle(Requests::make('GET', '/feeds/products'))->getBody();
            $body->read(1); // the feed has started
            $during = (int) ini_get('max_execution_time');
            $body->getContents();

            expect($during)->toBeGreaterThanOrEqual(600)->toBeLessThanOrEqual(3_600)
                ->and(ini_get('max_execution_time'))->toBe((string) $limit);
        } finally {
            set_time_limit(0);
        }
    })->with(['the image\'s limit' => [99], 'none' => [0]]);
});

describe('FeedVersion', function (): void {
    it('moves on every insert, update and delete of a product, and only then', function (): void {
        [$db] = feedDatabase(2);
        $feed = new ProductFeed($db, 'https://shop.example');
        $tags = [$feed->version()->etag];

        $tags[] = $feed->version()->etag; // nothing changed
        (void) $db->execute("UPDATE products SET stock = 9 WHERE id = 1")->expect('updated');
        $tags[] = $feed->version()->etag;
        (void) $db->execute("DELETE FROM products WHERE id = 2")->expect('deleted');
        $tags[] = $feed->version()->etag;
        (void) $db->execute(
            "INSERT INTO products (sku, title, description, price_minor, currency, stock) VALUES ('N', 't', 'd', 1, 'EUR', 1)",
        )->expect('inserted');
        $tags[] = $feed->version()->etag;

        expect($tags[0])->toMatch('#^W/"[0-9a-f]{32}"$#');
        expect($tags[1])->toBe($tags[0]);
        expect(array_unique(array_slice($tags, 1)))->toHaveCount(4);
    });

    it('tags another shop URL differently, since the links in the feed change', function (): void {
        [$db] = feedDatabase(1);

        expect(new ProductFeed($db, 'https://a.example')->version()->etag)
            ->not->toBe(new ProductFeed($db, 'https://b.example')->version()->etag);
    });

    it('decides whether the client has this version', function (array $headers, bool $known): void {
        $version = new FeedVersion('W/"abc"', new DateTimeImmutable('2026-12-15 10:00:00', new DateTimeZone('UTC')));
        $request = Requests::make('GET', '/feeds/products');
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        expect($version->isKnownBy($request))->toBe($known);
    })->with([
        'no validator' => [[], false],
        'the same tag' => [['If-None-Match' => 'W/"abc"'], true],
        'the tag made strong by a proxy' => [['If-None-Match' => '"abc"'], true],
        'the tag in a list' => [['If-None-Match' => '"x", W/"abc"'], true],
        'any tag' => [['If-None-Match' => '*'], true],
        'another tag' => [['If-None-Match' => 'W/"old"'], false],
        'the same second' => [['If-Modified-Since' => 'Tue, 15 Dec 2026 10:00:00 GMT'], true],
        'later' => [['If-Modified-Since' => 'Tue, 15 Dec 2026 11:00:00 GMT'], true],
        'earlier' => [['If-Modified-Since' => 'Tue, 15 Dec 2026 09:59:59 GMT'], false],
        'not an HTTP-date' => [['If-Modified-Since' => 'yesterday'], false],
        'an old tag outranks a fresh date' => [
            ['If-None-Match' => 'W/"old"', 'If-Modified-Since' => 'Tue, 15 Dec 2026 11:00:00 GMT'],
            false,
        ],
    ]);

    it('sends the date as an HTTP-date in GMT', function (): void {
        $version = new FeedVersion('W/"abc"', new DateTimeImmutable('2026-12-15 11:00:00', new DateTimeZone('+01:00')));

        expect($version->headers())->toBe([
            'ETag' => 'W/"abc"',
            'Last-Modified' => 'Tue, 15 Dec 2026 10:00:00 GMT',
            'Cache-Control' => 'no-cache',
        ]);
    });
});

describe('GET /feeds/products, again', function (): void {
    it('answers a client that has the current feed with a 304, without reading a product', function (): void {
        [$db, $path] = feedDatabase(3);
        $app = feedApp($path);

        $first = $app->handle(Requests::make('GET', '/feeds/products'));
        $etag = $first->getHeaderLine('ETag');
        expect($etag)->toStartWith('W/"');
        expect($first->getHeaderLine('Cache-Control'))->toBe('no-cache');
        expect($first->getHeaderLine('Last-Modified'))->toEndWith(' GMT');
        expect($first->getBody()->getContents())->toContain('</rss>');

        $db->execute('DROP TRIGGER products_deleted')->expect('dropped');
        $db->execute('DELETE FROM products')->expect('emptied'); // no product left to read, version unchanged
        $again = $app->handle(Requests::make('GET', '/feeds/products')->withHeader('If-None-Match', $etag));

        expect($again->getStatusCode())->toBe(304);
        expect($again->getHeaderLine('ETag'))->toBe($etag);
        expect($again->getHeaderLine('Last-Modified'))->toBe($first->getHeaderLine('Last-Modified'));
        expect((string) $again->getBody())->toBe('');

        $byDate = $app->handle(
            Requests::make('GET', '/feeds/products')->withHeader('If-Modified-Since', $first->getHeaderLine('Last-Modified')),
        );
        expect($byDate->getStatusCode())->toBe(304);
    });

    it('sends the new feed once a product changed', function (): void {
        [$db, $path] = feedDatabase(3);
        $app = feedApp($path);
        $etag = $app->handle(Requests::make('GET', '/feeds/products'))->getHeaderLine('ETag');

        $db->execute('UPDATE products SET stock = 0 WHERE id = 1')->expect('updated');
        $changed = $app->handle(Requests::make('GET', '/feeds/products')->withHeader('If-None-Match', $etag));

        expect($changed->getStatusCode())->toBe(200);
        expect($changed->getHeaderLine('ETag'))->not->toBe($etag);
        expect(count(simplexml_load_string($changed->getBody()->getContents())->channel->item))->toBe(3);
    });

    it('answers HEAD with the headers alone', function (): void {
        [, $path] = feedDatabase(3);

        $head = feedApp($path)->handle(Requests::make('HEAD', '/feeds/products'));

        expect($head->getStatusCode())->toBe(200);
        expect($head->getHeaderLine('ETag'))->toStartWith('W/"');
        expect($head->getHeaderLine('Content-Disposition'))->toBe('attachment; filename="products.xml"');
        expect((string) $head->getBody())->toBe('');
    });
});
