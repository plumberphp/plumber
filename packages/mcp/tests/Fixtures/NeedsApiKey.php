<?php

declare(strict_types=1);

namespace Plumber\Mcp\Tests\Fixtures;

/** Can't be autowired: nothing provides the string. */
final readonly class NeedsApiKey
{
    public function __construct(
        public string $apiKey,
    ) {}
}
