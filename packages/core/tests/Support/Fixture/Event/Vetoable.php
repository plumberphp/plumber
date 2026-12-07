<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Tests\Support\Fixture\Event;

use Psr\EventDispatcher\StoppableEventInterface;

final class Vetoable implements StoppableEventInterface
{
    /** @var list<string> */
    public array $heardBy = [];

    public bool $stopped = false;

    public int $asked = 0;

    public function isPropagationStopped(): bool
    {
        $this->asked++;

        return $this->stopped;
    }
}
