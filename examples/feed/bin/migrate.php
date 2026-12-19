<?php

declare(strict_types=1);

use Plumber\Database\Database;
use Plumber\Database\Driver\Sqlite;

require dirname(__DIR__) . '/vendor/autoload.php';

// Creates the SQLite file and applies the schema. Runs on every start (docker/entrypoint.d).
$path = (string) getenv('DB_PATH');
if ($path === '') {
    fwrite(STDERR, data: "Set DB_PATH to the SQLite file, e.g. /storage/app.sqlite.\n");
    exit(1);
}

new Database(new Sqlite($path))->script((string) file_get_contents(dirname(__DIR__) . '/database/schema.sql'));
echo "Schema applied to {$path}\n";
