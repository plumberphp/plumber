<?php

declare(strict_types=1);

namespace Plumber\Events\Tests\Support\Fixture\Event;

/** A static [class, method] listener on a class the container cannot build. */
abstract class StaticAudit
{
    public static function record(UserEvent $event): void
    {
        $event->heardBy[] = 'static audit';
    }

    public function instance(UserEvent $event): void
    {
        $event->heardBy[] = 'instance audit';
    }
}
