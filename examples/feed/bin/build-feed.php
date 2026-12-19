<?php

declare(strict_types=1);

use Feed\ProductFeed;
use Plumber\Database\Database;
use Plumber\Database\Driver\Sqlite;
use Plumber\Http\Enum\FileMode;

require dirname(__DIR__) . '/vendor/autoload.php';

// Writes the feed to a file, for a scheduled job: `php bin/build-feed.php public/files/products.xml`. The web server
// serves that file with Content-Length, ETag and Range, so a download that breaks resumes where it stopped (`curl -C -`,
// `wget -c`, Chrome's Resume), which a streamed response can't offer. Written next to the target, then renamed over
// it: a client never gets a half-written feed.
$target = $argv[1] ?? '';
if ($target === '') {
    fwrite(STDERR, data: "Usage: php bin/build-feed.php <file>\n");
    exit(1);
}

$feed = new ProductFeed(new Database(new Sqlite((string) getenv('DB_PATH'))), (string) getenv('FEED_SHOP_URL'));
$partial = "{$target}.partial";
$file = fopen($partial, mode: FileMode::WriteTruncate->value);
if ($file === false) {
    fwrite(STDERR, data: "Can't write {$partial}.\n");
    exit(1);
}

foreach ($feed->chunks() as $chunk) {
    fwrite($file, $chunk);
}

fclose($file);
rename($partial, $target);
printf("Wrote %s (%.1f MB).\n", $target, (int) filesize($target) / 1_048_576);
