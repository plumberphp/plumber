<?php

declare(strict_types=1);

namespace Plumber\Tests\Support\Fixture\Event;

class UserEvent
{
    /** @var list<string> */
    public array $heardBy = [];

    public function __construct(
        public readonly string $email = 'ada@example.com',
    ) {}
}
