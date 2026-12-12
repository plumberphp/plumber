---
description: "Where each kind of failure goes: Result for expected ones, ErrorMiddleware for exceptions, handlePhpErrors() for PHP warnings, deprecations and fatal errors, and how to send all of it to Sentry or Monolog through the PSR-3 logger."
---

# Error handling

Every failure ends in one place: the PSR-3 `LoggerInterface` bound in the container. Bind another logger and the
whole app reports there.

| Failure | Handled by | Result |
| --- | --- | --- |
| Expected (not found, validation, constraint) | a `Result` `Err`, mapped by the caller | the status you chose |
| Exception in the pipeline | `ErrorMiddleware` | JSON 500, logged with trace and causes |
| PHP warning or notice | `handlePhpErrors()` → `ErrorException` → `ErrorMiddleware` | JSON 500, logged |
| PHP deprecation | `handlePhpErrors()` | `warning` log line, the request goes on |
| Fatal error, uncaught exception outside a request | `handlePhpErrors()` | `critical` log line |
| Pipeline can't be built, emitter fails | `LastResort` ([Runtimes](/guide/runtimes)) | error log line, bare 500 |

<ArchifyDiagram name="error-routing" title="Where each kind of failure goes" :height="620" />

## PHP errors

A warning is not an exception, so `ErrorMiddleware` never sees it: `file_get_contents()` fails, the handler gets
`false` and carries on. Register the handlers once at boot, after binding the logger:

```php
$app = new App();
$app->handlePhpErrors();
```

- A warning or notice becomes an `ErrorException`: inside a request that is a logged 500 and no wrong value
  flowing on.
- A deprecation (yours or a dependency's) is logged as a `warning` and never fails the request.
- What `error_reporting()` masks or `@` silences is left to PHP.
- An uncaught exception and a fatal error found at shutdown are logged as `critical`. In a FrankenPHP worker the
  shutdown check runs when the worker exits.

The handlers are process-global and hold only the logger, so register them at boot, never per request. Code
that expects a warning around one call (`fopen`, `unserialize`) keeps its own scoped `set_error_handler()` and
restores the previous one, as `StreamIo` does.

## A production logger

`ErrorLogger` writes through `error_log()`: fine in Docker, where stderr is collected, but a server with log
files wants rotation and retention. Bind Monolog; nothing else in the app changes. Responses never carry the
details: a 500 body is `{"error": "Internal Server Error"}`, and the exception, trace and request go to the log.

```php
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\Processor\PsrLogMessageProcessor;
use Plumber\App;
use Psr\Log\LoggerInterface;

$handler = new RotatingFileHandler('/var/log/app/app.log', maxFiles: 14, level: Level::Info); // 14 daily files
$handler->setFormatter(new LineFormatter(includeStacktraces: true)->ignoreEmptyContextAndExtra());

$log = new Logger('app', processors: [new PsrLogMessageProcessor()]);
$log->pushHandler($handler);

$app = new App(debug: false); // true puts the exception and its trace in the response body: development only
$app->container->instance(LoggerInterface::class, $log);
$app->handlePhpErrors();
```

Bind the logger before `handlePhpErrors()` and before the first request. Then keep PHP itself out of the
response, in `php.ini` (or the image's `conf.d`):

```ini
display_errors = Off   ; a masked warning or a startup error would otherwise print into the body
log_errors = On
error_log = /var/log/app/php.log
```

Pass the same logger to the runtime, so a failure around the app (a container that can't build the pipeline, an
emitter that can't send) is logged there too, as `critical` with its trace:

```php
new SapiRuntime(logger: $log)->run($app); // or new FrankenPhpWorkerRuntime(logger: $log)
```

One kind of line still goes through `error_log()`: a failure while rendering an error, which means the logger
itself failed (`LastResort` also falls back to it). That is what the `error_log` setting above catches. Ship
that file next to `app.log`.

## Sentry

Sentry is a dependency, so it stays out of core: it plugs in as a logger. A decorator reports what
`ErrorMiddleware` and `handlePhpErrors()` log and passes every record on:

```php
use Plumber\Log\ErrorLogger;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Stringable;
use Sentry\State\Scope;
use Throwable;

final class SentryLogger extends AbstractLogger
{
    public function __construct(
        private readonly LoggerInterface $inner = new ErrorLogger(),
    ) {}

    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->inner->log($level, $message, $context);

        $exception = $context['exception'] ?? null;
        if (
            !$exception instanceof Throwable
            || !in_array($level, [LogLevel::ERROR, LogLevel::CRITICAL, LogLevel::ALERT, LogLevel::EMERGENCY], true)
        ) {
            return;
        }

        // withScope: what is set here is gone afterwards, so nothing leaks into the next request in a worker.
        \Sentry\withScope(static function (Scope $scope) use ($exception): void {
            \Sentry\captureException($exception);
        });
    }
}

\Sentry\init([
    'dsn' => getenv('SENTRY_DSN'),
    // Plumber reports through the logger; Sentry's own error, exception and fatal handlers would report twice.
    'default_integrations' => false,
]);

$app = new App();
$app->container->instance(LoggerInterface::class, new SentryLogger());
$app->handlePhpErrors();
```

A decorator is also the place for per-request context (`$scope->setTag('request_id', …)`), and `\Sentry\flush()`
at the end of a request if your runtime outlives it.

## Monolog and other services

Monolog is a PSR-3 logger, so bind it and add a handler. Sentry's `Sentry\Monolog\Handler` (or Bugsnag's,
Rollbar's, any `Monolog\Handler\*`) reports every record at its level and up:

```php
$log = new Monolog\Logger('app');
$log->pushHandler(new Monolog\Handler\StreamHandler('php://stderr'));
$log->pushHandler(new Sentry\Monolog\Handler(Sentry\SentrySdk::getCurrentHub(), Monolog\Level::Error));

$app->container->instance(LoggerInterface::class, $log);
```

Without a Monolog dependency, wrap any client's `captureException()` the way `SentryLogger` does.
