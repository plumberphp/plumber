<?php

declare(strict_types=1);

namespace Plumber\FrankenPhp\Tests\Unit\DocsExamples;

use LogicException;
use Plumber\App;
use Plumber\Container\Container;
use Plumber\FrankenPhp\Tests\Support\ErrorLog;
use Plumber\Http\Factory\HttpFactory;
use Plumber\Runtime\LastResort;
use Psr\Log\LoggerInterface;
use RuntimeException;

// The samples of docs/index.md ("When a request fails"), with the output the page prints. Change a sample there and
// change it here. The worker-mode pitfall moved to /guide/worker-mode, whose samples core's DocsExamplesTest runs.

describe('the documented request failures', function (): void {
    it('answers a throwing handler with the app\'s JSON 500', function (): void {
        $app = new App();
        $app->get('/boom', static fn(): never => throw new RuntimeException('boom'));
        $response = null;

        ErrorLog::capture(static function () use ($app, &$response): void {
            $response = $app->handle(new HttpFactory()->createServerRequest('GET', '/boom'));
        });

        expect($response->getStatusCode())->toBe(500)
            ->and((string) $response->getBody())->toBe('{"error":"Internal Server Error"}');
    });

    it('leaves a broken binding to LastResort, which logs one line and fails every request the same way', function (): void {
        $container = new Container();
        $container->set(LoggerInterface::class, static fn() => throw new LogicException('LOG_FILE is not set'));
        $app = new App($container);
        $app->get('/', static fn(): array => []);
        $serve = static fn() => LastResort::serve(static function () use ($app): void {
            $app->handle(new HttpFactory()->createServerRequest('GET', '/'));
        });

        // A CLI test run may already have sent headers: http_response_code() then only warns.
        set_error_handler(static fn(int $no, string $message): bool => str_contains($message, 'http_response_code()'));

        try {
            $logs = [ErrorLog::capture($serve), ErrorLog::capture($serve)];
        } finally {
            restore_error_handler();
        }

        $line = '[plumber] LogicException: LOG_FILE is not set in ' . __FILE__ . ':'; // where the factory throws

        expect($logs[0])->toContain($line)
            ->and($logs[1])->toContain($line);
    });
});
