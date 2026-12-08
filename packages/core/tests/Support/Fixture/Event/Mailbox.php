<?php

declare(strict_types=1);

namespace Plumber\Tests\Support\Fixture\Event;

final class Mailbox
{
    /** @var list<string> */
    public array $sent = [];
}
