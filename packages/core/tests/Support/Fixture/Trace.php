<?php

declare(strict_types=1);

namespace Plumber\Tests\Support\Fixture;

/** Shared, mutable list of events, injected where order matters. */
final class Trace
{
    /** @var list<string> */
    public array $events = [];
}
