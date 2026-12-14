<?php

declare(strict_types=1);

namespace Bench;

use flight\Engine;

/** Flight's middleware shape: an object with before(). */
final readonly class FlightHeader
{
    public function __construct(
        private Engine $app,
        private string $name,
    ) {}

    /** @param array<string, mixed> $params */
    public function before(array $params): void
    {
        $this->app->response()->header($this->name, '1');
    }
}
