<?php

declare(strict_types=1);

use Plumber\Database\Database;
use Plumber\Database\Driver\Sqlite;

require dirname(__DIR__) . '/vendor/autoload.php';

// Creates the database file on the volume and applies the schema. Runs on every start (docker/entrypoint.d), not
// as Fly's release_command: that temporary Machine has no volume.
$path = (string) getenv('DB_PATH');
if ($path === '') {
    fwrite(STDERR, "Set DB_PATH to the SQLite file, e.g. /storage/app.sqlite.\n");
    exit(1);
}

new Database(new Sqlite($path))->script((string) file_get_contents(dirname(__DIR__) . '/database/schema.sql'));
echo "Schema applied to {$path}\n";
