<?php

declare(strict_types=1);

namespace Plumber\Events\Tests\Support\Fixture\Event;

/** Has the listener methods asked for, but neither is public. */
final class HiddenListener
{
    private function record(object $event): void {}

    protected function notify(object $event): void {}
}
