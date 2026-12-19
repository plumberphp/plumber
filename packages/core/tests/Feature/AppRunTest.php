<?php

declare(strict_types=1);

namespace Plumber\Tests\Feature;

use Closure;
use LogicException;
use Override;
use Plumber\App;
use Plumber\Runtime\Contract\RuntimeInterface;
use Plumber\Runtime\SapiRuntime;
use Plumber\Tests\Support\RecordingLogger;
use Plumber\Tests\Support\TestApp;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use ReflectionMethod;

/** Records what App::run() hands it, and serves nothing. */
final class RecordingRuntime implements RuntimeInterface
{
    public ?RequestHandlerInterface $handler = null;

    public ?LoggerInterface $logger = null;

    public int $runs = 0;

    #[Override]
    public function run(RequestHandlerInterface $handler, ?LoggerInterface $logger = null): void
    {
        ++$this->runs;
        $this->handler = $handler;
        $this->logger = $logger;
    }
}

/** Runs the app, then takes PHP's error handlers back off: run() installs them for the whole process. */
function coreRunApp(App $app, RuntimeInterface $runtime): void
{
    try {
        $app->run($runtime);
    } finally {
        restore_error_handler();
        restore_exception_handler();
    }
}

describe('App::run()', function (): void {
    it('hands the runtime the app and the app\'s logger', function (): void {
        $logger = new RecordingLogger();
        $app = TestApp::make($logger);
        $runtime = new RecordingRuntime();

        coreRunApp($app, $runtime);

        expect($runtime->runs)
            ->toBe(1)
            ->and($runtime->handler)
            ->toBe($app)
            ->and($runtime->logger)
            ->toBe($logger);
    });

    it('installs PHP\'s error handlers before the runtime serves anything', function (): void {
        $app = TestApp::make();
        $installed = null;
        $runtime = new class($installed) implements RuntimeInterface {
            public function __construct(
                private mixed &$installed,
            ) {}

            #[Override]
            public function run(RequestHandlerInterface $handler, ?LoggerInterface $logger = null): void
            {
                $this->installed = set_error_handler(static fn(): bool => true);
                restore_error_handler();
            }
        };

        coreRunApp($app, $runtime);

        expect($installed)->toBeInstanceOf(Closure::class);
    });

    it('fails at boot on a duplicate route, before the runtime runs', function (): void {
        $app = TestApp::make();
        $app->get('/orders/{id}', static fn(): array => []);
        $app->get('/orders/{number}', static fn(): array => []);
        $runtime = new RecordingRuntime();

        expect(static fn() => coreRunApp($app, $runtime))
            ->toThrow(LogicException::class, 'GET /orders/{number} is never reached')
            ->and($runtime->runs)
            ->toBe(0);
    });

    it('serves through SapiRuntime unless told otherwise', function (): void {
        $default = new ReflectionMethod(App::class, 'run')->getParameters()[0]->getDefaultValue();

        expect($default)->toBeInstanceOf(SapiRuntime::class);
    });
});
