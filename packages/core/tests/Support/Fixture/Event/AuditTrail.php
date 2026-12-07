<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Tests\Support\Fixture\Event;

/** A [class, method] listener. */
final class AuditTrail
{
    public function record(AuditableEvent&UserEvent $event): void
    {
        $event->heardBy[] = 'audit';
    }
}
