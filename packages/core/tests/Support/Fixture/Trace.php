<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Tests\Support\Fixture;

/** Shared, mutable list of events, injected where order matters. */
final class Trace
{
    /** @var list<string> */
    public array $events = [];
}
