<?php

declare(strict_types=1);

// Runs a failing request under php-cgi, behind LastResort. With EARLY_OUTPUT set, the response has started by then.
use Plumber\Runtime\LastResort;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

if (getenv('EARLY_OUTPUT') !== false) {
    echo 'early|';
}

LastResort::serve(static fn() => throw new RuntimeException('late'));

echo 'survived';
