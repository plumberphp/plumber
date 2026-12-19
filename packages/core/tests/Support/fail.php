<?php

declare(strict_types=1);

// Runs a failing request under php-cgi, behind LastResort. With EARLY_OUTPUT set, the response has started by then.
use Plumber\Http\Enum\FileMode;
use Plumber\Http\Enum\PhpStream;
use Plumber\Runtime\LastResort;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

if (getenv('EARLY_OUTPUT') !== false) {
    echo 'early|';
}

LastResort::serve(static function (): void {
    if (getenv('WRITE_ONLY_BODY') !== false) {
        // A handler's cookie, then a body the emitter cannot read: the response must become a clean 500.
        $factory = new Plumber\Http\Factory\HttpFactory();
        $response = $factory->createResponse(200)
            ->withHeader('Set-Cookie', 'sid=abc')
            ->withBody($factory->createStreamFromFile(PhpStream::Output->value, FileMode::WriteTruncate));
        new Plumber\Runtime\SapiEmitter()->emit($response);
    }

    throw new RuntimeException('late');
});

echo 'survived';
