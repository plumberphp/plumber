<?php

declare(strict_types=1);

use Plumber\Database\Contract\DatabaseInterface;
use Plumber\Database\Database;
use Plumber\Database\Driver\Sqlite;
use Plumber\Result\Result;

use function Plumber\Result\ok;

require dirname(__DIR__) . '/vendor/autoload.php';

// Fills an empty products table with fake products: `php bin/seed.php 1000000`, or SEED_ROWS. A table that has rows
// is left alone, so the entrypoint can run it on every start. Some titles hold `&`, `<` and a control character, to
// show the feed escapes and cleans them.
$rows = (int) ($argv[1] ?? getenv('SEED_ROWS'));
$db = new Database(new Sqlite((string) getenv('DB_PATH')));
if ($rows < 1 || $db->fetchOne('SELECT 1 FROM products LIMIT 1')->isOk()) {
    echo "Nothing to seed.\n";
    exit(0);
}

$started = hrtime(true);
for ($from = 1; $from <= $rows; $from += 10_000) {
    // One transaction per 10,000 rows: a commit per row would take SQLite minutes.
    (void) $db
        ->transaction(static function (DatabaseInterface $db) use ($from, $rows): Result {
            foreach (range($from, min($from + 9_999, $rows)) as $n) {
                (void) $db
                    ->execute(
                        <<<'SQL'
                            INSERT INTO
                              products (sku, title, description, price_minor, currency, stock)
                            VALUES
                              (:sku, :title, :description, :price, 'EUR', :stock)
                            SQL,
                        [
                            'sku' => sprintf('SKU-%08d', $n),
                            'title' => ($n % 97) === 0 ? "Bolts & nuts <M{$n}>\x01" : "Product {$n}",
                            'description' => "Fake product number {$n}, for the feed example. Ünïcödé is fine 🚀.",
                            'price' => 99 + (($n * 37) % 100_000),
                            'stock' => $n % 5,
                        ],
                    )
                    ->expect('a new SKU breaks no constraint');
            }

            return ok(null);
        })
        ->expect('the seed transaction commits');
}

printf("Seeded %d products in %.1f s.\n", $rows, (hrtime(true) - $started) / 1e9);
