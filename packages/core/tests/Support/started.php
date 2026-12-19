<?php

declare(strict_types=1);

// Installs PhpErrors, starts the response, then fails as the first argument says: "fatal" runs out of memory, anything
// else throws. A file, not `php -r`: PHP does not call the exception handler for code given on the command line.
use Plumber\Log\ErrorLogger;
use Plumber\Log\Internal\PhpErrors;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

new PhpErrors(new ErrorLogger())->register();

echo 'early|';

if (($argv[1] ?? '') === 'fatal') {
    ini_set('memory_limit', '32M');
    str_repeat('x', 64 * 1_024 * 1_024);
}

throw new RuntimeException('late');
