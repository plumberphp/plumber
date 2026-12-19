<?php

declare(strict_types=1);

// Serves GET / through App::run() under php-cgi. The handler (an outer middleware for "outer", the runtime for
// "uncaught") first sets headers the PHP way: header(), setcookie(), setrawcookie(), a Location that also makes the
// status a 302, and a header_register_callback() that adds more when the headers go out. Then it fails as the FAILURE
// variable says, holding an object whose destructor sets a cookie. Whatever answers the failure must send none of them.
use Plumber\App;
use Plumber\Http\Exception\HttpException;
use Plumber\Runtime\Contract\RuntimeInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

// As in production: a fatal error printed into the response would send the headers before anyone could drop them.
ini_set('display_errors', '0');
// PHP's default, which php.ini-production turns on: a trace keeps each frame's arguments until the exception is freed.
ini_set('zend.exception_ignore_args', '0');

final class SetsCookieWhenFreed
{
    public function __destruct()
    {
        setcookie('leak', 'destructor');
    }
}

/**
 * Fails as $failure says. $freed is an argument of this frame, so the exception's trace holds it.
 */
function plumberFailHolding(string $failure, SetsCookieWhenFreed $freed): void
{
    match ($failure) {
        'http' => throw new HttpException(403, headers: ['X-Own' => 'kept']),
        'warning' => trigger_error('bad value', E_USER_WARNING),
        'fatal' => (static function (): void {
            ini_set('memory_limit', '32M');
            str_repeat('x', 64 * 1_024 * 1_024);
        })(),
        default => throw new RuntimeException($failure),
    };
}

$failure = (string) getenv('FAILURE');
$setRawHeaders = static function (): void {
    header('X-Leak: header');
    setcookie('leak', 'setcookie');
    setrawcookie('raw', 'setrawcookie');
    header('Location: /elsewhere');
    header_register_callback(static function (): void {
        header('X-Leak: callback');
        setcookie('leak', 'callback');
    });
};

$app = new App();
$app->get('/', static function () use ($failure, $setRawHeaders): array {
    $setRawHeaders();
    plumberFailHolding($failure, new SetsCookieWhenFreed());

    return ['ok' => true];
});

if ($failure === 'outer') {
    // Outside ErrorMiddleware: LastResort answers.
    $app->outerMiddleware(static function () use ($setRawHeaders): never {
        $setRawHeaders();
        plumberFailHolding('outer middleware', new SetsCookieWhenFreed());

        throw new LogicException('unreachable');
    });
}

if ($failure !== 'uncaught') {
    $app->run();

    return;
}

// A runtime of your own that skips LastResort: the failure escapes to PHP's exception handler, which run() installed.
$app->run(new readonly class($setRawHeaders) implements RuntimeInterface {
    public function __construct(
        private Closure $setRawHeaders,
    ) {}

    #[Override]
    public function run(RequestHandlerInterface $handler, ?LoggerInterface $logger = null): void
    {
        ($this->setRawHeaders)();
        plumberFailHolding('outside the app', new SetsCookieWhenFreed());
    }
});
