<?php

declare(strict_types=1);

namespace Plumber\Tests\Support;

use Plumber\App;
use Plumber\Container\Container;
use Psr\Log\LoggerInterface;

final class TestApp
{
    /** An App that logs into $logger instead of the error log, with a fresh container. */
    public static function make(?RecordingLogger $logger = null, bool $debug = false): App
    {
        $container = new Container();
        $container->instance(LoggerInterface::class, $logger ?? new RecordingLogger());

        return new App($container, $debug);
    }
}
